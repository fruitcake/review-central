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
 * @property int $user_id
 * @property string $repository
 * @property string $name
 * @property string|null $disk
 * @property string|null $path
 * @property string|null $mime_type
 * @property int|null $size
 * @property CarbonInterface|null $uploaded_at
 * @property-read Tenant $tenant
 * @property-read User $user
 */
class PullRequestImage extends Model
{
    /** @use HasFactory<PullRequestImageFactory> */
    use HasFactory;

    use MassPrunable;

    /** Minutes the upload address works. */
    public const UPLOAD_MINUTES = 15;

    /** The largest image taken. */
    public const MAX_BYTES = 10 * 1024 * 1024;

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

    public function isUploaded(): bool
    {
        return $this->path !== null;
    }

    /**
     * Keeps the file, once: an address that was put in a description shows the same image for good.
     *
     * @param  array{0: int, 1: int, 2: int}  $size  What getimagesizefromstring() said of it.
     */
    public function keep(string $contents, array $size): void
    {
        $disk = self::diskToKeepOn();
        $path = self::FOLDER.'/'.$this->key.(image_type_to_extension($size[2]) ?: '');

        Storage::disk($disk)->put($path, $contents);

        $this->forceFill([
            'disk' => $disk,
            'path' => $path,
            'mime_type' => image_type_to_mime_type($size[2]),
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
     * The Cloudflare bucket the reviews use, once the platform settings give it
     * one, for every server to reach; otherwise the default disk.
     */
    public static function diskToKeepOn(): string
    {
        $bucket = (string) config('review.cloudflare.disk');

        return filled(config("filesystems.disks.{$bucket}.key")) && filled(config("filesystems.disks.{$bucket}.bucket"))
            ? $bucket
            : (string) config('filesystems.default');
    }

    protected function storage(): Filesystem
    {
        return Storage::disk($this->disk ?? (string) config('filesystems.default'));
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
