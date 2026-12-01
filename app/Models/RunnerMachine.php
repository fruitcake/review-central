<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A machine of someone in the tenant that takes reviews off the local runner's
 * queue and runs them itself: a colleague's laptop, with their own login at the
 * AI provider.
 *
 * An admin adds it, which is the tenant saying it trusts what this machine sends
 * back as a review. It is known by a token, kept here only as a hash.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 * @property string $name
 * @property string $token_hash
 * @property CarbonInterface|null $last_seen_at
 * @property-read Tenant $tenant
 * @property-read User $user
 */
class RunnerMachine extends Model
{
    /** What a token starts with, so one found in a log or a file is recognised. */
    public const PREFIX = 'rcr_';

    /** Seconds after its last call a machine still counts as there to take a review. */
    public const SEEN_SECONDS = 900;

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /**
     * Adds a machine and hands back its token, the only time it can be read.
     *
     * @return array{0: self, 1: string}
     */
    public static function register(Tenant $tenant, User $user, string $name): array
    {
        $token = self::PREFIX.Str::random(48);

        $machine = self::query()->create([
            'tenant_id' => $tenant->getKey(),
            'user_id' => $user->getKey(),
            'name' => $name,
            'token_hash' => self::hash($token),
        ]);

        return [$machine, $token];
    }

    public static function byToken(string $token): ?self
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return null;
        }

        return self::query()->where('token_hash', self::hash($token))->first();
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Whether it asked for work a short while ago, so a review queued now has a
     * machine to wait for.
     */
    public function isThere(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::SEEN_SECONDS));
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
