<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\SecurityAuditFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A security audit a team's admins wrote themselves, for one issue such as a CVE:
 * what it is, and how to tell whether a repository has it. Each time it is run
 * on a repository, that is a security review of its main branch that looks for
 * this issue alone, and a person can then have Claude make a fix for it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $tenant_id
 * @property int|null $user_id
 * @property string $title
 * @property string $prompt What the audit is told about the issue, in the admin's words
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Tenant $tenant
 * @property-read User|null $user
 */
class SecurityAudit extends Model
{
    /** @use HasFactory<SecurityAuditFactory> */
    use HasFactory;

    use HasUuids;

    /** The longest prompt one may have: it goes whole into every run's prompt. */
    public const MAX_PROMPT = 20_000;

    protected $guarded = [];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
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

    /**
     * What a run is told, as the audit reads when the run is queued: kept with
     * the run, so an edit afterwards changes neither its review nor its fix.
     *
     * @return array{title: string, prompt: string}
     */
    public function issue(): array
    {
        return ['title' => $this->title, 'prompt' => $this->prompt];
    }

    /**
     * The issue as a run's files have it: its title as a heading, then the prompt.
     *
     * @param  array{title: string, prompt: string}  $issue
     */
    public static function issueText(array $issue): string
    {
        return "# {$issue['title']}\n\n".trim($issue['prompt'])."\n";
    }

    /**
     * Its runs, one security review of a repository each.
     *
     * @return HasMany<ReviewRun, $this>
     */
    public function reviewRuns(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }
}
