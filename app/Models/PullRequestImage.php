<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\PullRequestImageFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * An image an agent uploaded to show in a pull request's description, such as a
 * screenshot of the change: neither Bitbucket nor GitHub takes one by its API.
 *
 * The upload-image tool hands out an address to upload to, signed for the user
 * and a short while. Each upload is kept at an address made from its contents:
 * the same file again gets the same address, another file another one, so an
 * address once put in a description always shows the same image, and an upload
 * that went wrong is simply done again. Anyone who has the address can open it,
 * as the host's image proxy fetches it without signing in.
 *
 * @property int $id
 * @property string $key
 * @property int|null $tenant_id
 * @property int|null $user_id
 * @property string $repository
 * @property string $name
 * @property string $disk
 * @property string|null $bucket
 * @property string $path
 * @property string $mime_type
 * @property int $size
 * @property CarbonInterface|null $created_at
 * @property-read Tenant|null $tenant
 * @property-read User|null $user
 */
class PullRequestImage extends Model
{
    /** @use HasFactory<PullRequestImageFactory> */
    use HasFactory;

    use Prunable;

    /** Minutes the upload address works. */
    public const UPLOAD_MINUTES = 15;

    /** The largest image taken: PHP's own default limit on a request's body, so a server left at it takes it too. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** The folder of the disk they are kept in. */
    public const FOLDER = 'pull-request-images';

    /** The kinds of image taken, by their type for getimagesize(): no SVG, which can run script. */
    public const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /**
     * Where the user uploads an image for the repository to, for a short while.
     */
    public static function uploadUrl(User $user, Repository $repository, string $name): string
    {
        return URL::temporarySignedRoute('api.pull-request-images.upload', now()->addMinutes(self::UPLOAD_MINUTES), [
            'user' => $user->getKey(),
            'tenant' => $repository->tenant_id,
            'repository' => $repository->fullName(),
            'name' => $name,
        ]);
    }

    /**
     * The type of image the file is, for getimagesize(), or null when it is not one taken.
     */
    public static function imageType(string $contents): ?int
    {
        $size = $contents === '' ? false : @getimagesizefromstring($contents);

        return $size !== false && in_array($size[2], self::TYPES, true) ? $size[2] : null;
    }

    /**
     * Keeps an upload, or finds it kept already: the same file of the same
     * tenant has the same key. Two uploads of it at once write the same bytes to
     * the same place, and one record wins.
     *
     * @param  int  $type  What imageType() said of it.
     * @return self|null null when the disk did not take the file
     */
    public static function keep(Tenant $tenant, ?User $user, string $repository, string $name, string $contents, int $type): ?self
    {
        $key = substr(hash_hmac('sha256', $tenant->getKey().':'.$contents, (string) config('app.key')), 0, 40);

        if (($kept = self::query()->where('key', $key)->first()) !== null) {
            return $kept;
        }

        $disk = self::diskToKeepOn();
        $path = self::FOLDER.'/'.$tenant->getKey().'/'.$key.(image_type_to_extension($type) ?: '');

        if (! rescue(fn (): bool => Storage::disk($disk)->put($path, $contents) !== false, false)) {
            return null;
        }

        return self::query()->createOrFirst(['key' => $key], [
            'tenant_id' => $tenant->getKey(),
            'user_id' => $user?->getKey(),
            'repository' => $repository,
            'name' => $name,
            'disk' => $disk,
            'bucket' => config("filesystems.disks.{$disk}.bucket"),
            'path' => $path,
            'mime_type' => image_type_to_mime_type($type),
            'size' => strlen($contents),
        ]);
    }

    /**
     * The file, or null when it is not there (anymore).
     */
    public function contents(): ?string
    {
        return rescue(fn (): ?string => $this->storage()->get($this->path), null, report: false);
    }

    /**
     * The Cloudflare bucket the reviews use, once the platform settings give it
     * all it needs, for every server to reach; otherwise the default disk.
     */
    public static function diskToKeepOn(): string
    {
        $bucket = (string) config('review.cloudflare.disk');
        $settings = (array) config("filesystems.disks.{$bucket}");

        return collect(['key', 'secret', 'bucket', 'endpoint'])->every(fn (string $setting): bool => filled($settings[$setting] ?? null))
            ? $bucket
            : (string) config('filesystems.default');
    }

    /**
     * The disk it was kept on, with the bucket it went to: another one set on
     * that disk since does not have it. A key for the new bucket alone does not
     * reach the old one; whoever moves to another bucket moves the files along.
     */
    protected function storage(): Filesystem
    {
        $settings = (array) config("filesystems.disks.{$this->disk}");

        if ($this->bucket !== null && ($settings['bucket'] ?? null) !== $this->bucket) {
            return Storage::build(['bucket' => $this->bucket] + $settings);
        }

        return Storage::disk($this->disk);
    }

    /**
     * Where it is shown, to put in a description.
     */
    public function url(): string
    {
        return route('api.pull-request-images.show', ['key' => $this->key]);
    }

    /**
     * The image as markdown, to put in the description as it is.
     */
    public function markdown(): string
    {
        $alt = trim((string) preg_replace('/[\s\[\]]+/', ' ', pathinfo($this->name, PATHINFO_FILENAME))) ?: 'image';

        return "![{$alt}]({$this->url()})";
    }

    /**
     * The images of a tenant that was removed: their files go first.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->whereNull('tenant_id');
    }

    /**
     * Removes the file, then the record. A file the disk did not remove keeps its
     * record, for the next night to try again.
     */
    public function prune(): bool
    {
        $gone = rescue(fn (): bool => $this->storage()->delete($this->path) || ! $this->storage()->exists($this->path), false);

        return $gone && (bool) $this->delete();
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
