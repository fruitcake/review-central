<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\PullRequestImageFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * An image an agent uploads to show in a pull request's description, such as a
 * screenshot of the change: neither Bitbucket nor GitHub takes one by its API.
 *
 * The upload-image tool makes one for the user and hands out an address to
 * upload the file to, signed for a short while. Once it is there, it is shown at
 * an address of its own that anyone who has it can open, as the host's image
 * proxy fetches it without signing in: the key is long and random for that.
 *
 * @property int $id
 * @property string $key
 * @property int $tenant_id
 * @property int|null $user_id
 * @property string $repository
 * @property string $name
 * @property string|null $disk
 * @property string|null $bucket
 * @property string|null $path
 * @property string|null $mime_type
 * @property int|null $size
 * @property CarbonInterface|null $uploaded_at
 * @property-read Tenant $tenant
 * @property-read User|null $user
 */
class PullRequestImage extends Model
{
    /** @use HasFactory<PullRequestImageFactory> */
    use HasFactory;

    use MassPrunable;

    /** Minutes the upload address works. */
    public const UPLOAD_MINUTES = 15;

    /** The largest image taken: PHP's own default limit on a request's body, so a server left at it takes it too. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** The most pixels taken, so decoding one to check it cannot run out of memory. */
    public const MAX_PIXELS = 40_000_000;

    /** The folder of the disk they are kept in. */
    public const FOLDER = 'pull-request-images';

    /** The kinds of image taken, by their type for getimagesize(): no SVG, which can run script. */
    public const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['size' => 'integer', 'uploaded_at' => 'datetime'];
    }

    /**
     * A new one for the user to upload to.
     */
    public static function start(User $user, Repository $repository, string $name): self
    {
        return self::query()->create([
            'key' => Str::random(40),
            'tenant_id' => $repository->tenant_id,
            'user_id' => $user->getKey(),
            'repository' => $repository->fullName(),
            'name' => $name,
        ]);
    }

    /**
     * The type of image the file is, for getimagesize(), or null when it is not
     * one taken: another kind, too large to decode, or one that does not decode,
     * such as a screenshot cut off halfway.
     */
    public static function imageType(string $contents): ?int
    {
        $size = $contents === '' ? false : @getimagesizefromstring($contents);

        if ($size === false || ! in_array($size[2], self::TYPES, true) || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        return @imagecreatefromstring($contents) === false ? null : $size[2];
    }

    public function isUploaded(): bool
    {
        return $this->path !== null;
    }

    /**
     * Keeps the file, once: an address that was put in a description shows the
     * same image for good. Nothing is recorded when the disk did not take it, so
     * the same upload address can be tried again.
     *
     * @param  int  $type  What imageType() said of it.
     * @return bool whether the disk took it
     */
    public function keep(string $contents, int $type): bool
    {
        $disk = self::diskToKeepOn();
        $path = self::FOLDER.'/'.$this->tenant_id.'/'.$this->key.(image_type_to_extension($type) ?: '');

        if (! rescue(fn (): bool => Storage::disk($disk)->put($path, $contents) !== false, false)) {
            return false;
        }

        return $this->forceFill([
            'disk' => $disk,
            'bucket' => config("filesystems.disks.{$disk}.bucket"),
            'path' => $path,
            'mime_type' => image_type_to_mime_type($type),
            'size' => strlen($contents),
            'uploaded_at' => now(),
        ])->save();
    }

    /**
     * The file, or null when it is not there (anymore).
     */
    public function contents(): ?string
    {
        if ($this->path === null) {
            return null;
        }

        return rescue(fn (): ?string => $this->storage()->get((string) $this->path), null, report: false);
    }

    /**
     * Removes the files of a tenant that is removed: its records go with it by
     * the foreign key, and leave the files behind.
     */
    public static function forgetFilesOf(Tenant $tenant): void
    {
        self::query()->whereBelongsTo($tenant)->whereNotNull('path')->each(function (self $image): void {
            $image->storage()->delete((string) $image->path);
        });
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
     * that disk since does not have it.
     */
    protected function storage(): Filesystem
    {
        $disk = $this->disk ?? (string) config('filesystems.default');
        $settings = (array) config("filesystems.disks.{$disk}");

        if ($this->bucket !== null && ($settings['bucket'] ?? null) !== $this->bucket) {
            return Storage::build(['bucket' => $this->bucket] + $settings);
        }

        return Storage::disk($disk);
    }

    /**
     * Where it is shown, to put in a description.
     */
    public function url(): string
    {
        return route('api.pull-request-images.show', ['key' => $this->key]);
    }

    /**
     * Where its file is uploaded to, for a short while.
     */
    public function uploadUrl(): string
    {
        return URL::temporarySignedRoute('api.pull-request-images.upload', now()->addMinutes(self::UPLOAD_MINUTES), ['key' => $this->key]);
    }

    /**
     * The ones never uploaded to, once their address no longer works.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->whereNull('path')->where('created_at', '<', now()->subDay());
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
