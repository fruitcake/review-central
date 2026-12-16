<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ManualReviewAccess;
use App\Enums\ReviewCommandAccess;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $monthly_budget In the tenant's currency
 * @property string $currency
 * @property string $timezone The zone its times are shown in
 * @property array<int, string>|null $sign_in_domains The organisations' domains whose people may join by signing in
 * @property array<string, mixed>|null $theme_colors Its own ink, accent and button colour, each a hex colour or left out
 * @property ReviewCommandAccess $review_command Who may start a review by commenting /review
 * @property array<int, string>|null $review_command_accounts The trusted source control accounts, by nickname or account ID: who may comment /review when only they may, and whose pull requests are reviewed where only theirs are
 * @property bool $security_update_agent Where Composer finds no update that fits, Claude is asked to make one, for every repository that does not set its own
 * @property bool $review_forks Whether a pull request from a fork is reviewed on a push and on a comment
 * @property bool $reviews_on_push Whether a repository whose reviews are on starts one by itself; off, only a person does, from the panel or with /review
 * @property ManualReviewAccess $manual_review Who may review a pull request by hand and have it posted
 * @property array{cooldown_days?: int|null, malware?: bool, advisories?: bool, platform_php?: bool}|null $security_rules What every repository of the team has to set in its own configuration: see SecurityRules
 */
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
        'timezone' => 'UTC',
        'review_command' => 'anyone',
        'review_forks' => false,
        'reviews_on_push' => true,
        'security_update_agent' => false,
        'manual_review' => 'admins',
    ];

    /**
     * Whether a push starts a review on the team's repositories whose reviews are
     * on. Only an explicit off counts: before the column exists, it is on.
     */
    public function reviewsOnPush(): bool
    {
        return $this->reviews_on_push !== false;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_budget' => 'decimal:2',
            'theme_colors' => 'array',
            'sign_in_domains' => 'array',
            'review_command' => ReviewCommandAccess::class,
            'review_command_accounts' => 'array',
            'review_forks' => 'boolean',
            'reviews_on_push' => 'boolean',
            'security_update_agent' => 'boolean',
            'manual_review' => ManualReviewAccess::class,
            'security_rules' => 'array',
        ];
    }

    /**
     * Whether the author of a comment may start a review with `/review`. An account
     * is matched by its account ID, or by its nickname whatever its case; a display
     * name is not, since anyone can take any.
     */
    public function allowsReviewCommandFrom(?string $accountId, ?string $nickname): bool
    {
        return match ($this->review_command) {
            ReviewCommandAccess::Anyone => true,
            ReviewCommandAccess::Nobody => false,
            ReviewCommandAccess::Listed => $this->trusts($accountId, $nickname),
        };
    }

    /**
     * Whether an account is one of the team's trusted accounts: those that may
     * comment /review when only they may, and whose pull requests a repository
     * that reviews only theirs reviews by itself. Matched as above.
     */
    public function trusts(?string $accountId, ?string $nickname): bool
    {
        return collect($this->review_command_accounts ?? [])
            ->map(fn (mixed $account): string => mb_strtolower(trim((string) $account)))
            ->filter()
            ->intersect(array_filter([
                $accountId === null || $accountId === '' ? null : mb_strtolower($accountId),
                $nickname === null || $nickname === '' ? null : mb_strtolower($nickname),
            ]))
            ->isNotEmpty();
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    /**
     * The apps it added for itself, beside the ones the installation gives it.
     *
     * @return HasMany<IntegrationApp, $this>
     */
    public function integrationApps(): HasMany
    {
        return $this->hasMany(IntegrationApp::class);
    }

    /**
     * @return HasMany<Connection, $this>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /**
     * @return HasMany<Repository, $this>
     */
    public function repositories(): HasMany
    {
        return $this->hasMany(Repository::class);
    }

    /**
     * @return HasMany<TicketSource, $this>
     */
    public function ticketSources(): HasMany
    {
        return $this->hasMany(TicketSource::class);
    }

    /**
     * @return HasMany<ReviewQuestion, $this>
     */
    public function reviewQuestions(): HasMany
    {
        return $this->hasMany(ReviewQuestion::class);
    }

    /**
     * @return HasMany<OpenFinding, $this>
     */
    public function openFindings(): HasMany
    {
        return $this->hasMany(OpenFinding::class);
    }

    /**
     * @return HasMany<ReviewRule, $this>
     */
    public function reviewRules(): HasMany
    {
        return $this->hasMany(ReviewRule::class);
    }

    /**
     * @return HasMany<ReviewRun, $this>
     */
    public function reviewRuns(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }

    /**
     * The security audits its admins wrote themselves.
     *
     * @return HasMany<SecurityAudit, $this>
     */
    public function securityAudits(): HasMany
    {
        return $this->hasMany(SecurityAudit::class);
    }

    /**
     * @return HasMany<ReviewSetting, $this>
     */
    public function reviewSettings(): HasMany
    {
        return $this->hasMany(ReviewSetting::class);
    }

    /**
     * @return HasMany<ReviewInstruction, $this>
     */
    public function reviewInstructions(): HasMany
    {
        return $this->hasMany(ReviewInstruction::class);
    }
}
