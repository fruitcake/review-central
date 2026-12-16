<?php

declare(strict_types=1);

namespace App\Models;

use App\Connections\SourceControlDriver;
use App\Enums\ReviewsFrom;
use App\Runners\ReviewRunner;
use App\Runners\Runners;
use App\SourceControl\FiltersSecrets;
use App\SourceControl\ReadOnlyClient;
use App\SourceControl\SourceControl;
use App\Support\SecretFilter;
use Carbon\CarbonInterface;
use Database\Factories\RepositoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $connection_id
 * @property string $workspace
 * @property string $slug
 * @property string|null $name
 * @property string|null $review_runner
 * @property bool $reviews_enabled
 * @property ReviewsFrom $reviews_from Whose pull requests are reviewed by themselves, while reviews_enabled
 * @property array<int, string>|null $review_stack
 * @property array<int, string>|null $review_available_providers
 * @property CarbonInterface|null $review_available_at
 * @property CarbonInterface|null $webhook_received_at
 * @property CarbonInterface|null $audited_at When the composer.lock on the main branch was last checked against the advisories.
 * @property string|null $production_environment The environment that is live, by its slug on the host, where it is not found by itself.
 * @property string|null $production_commit The commit production runs, as the host's deployments say.
 * @property CarbonInterface|null $production_deployed_at
 * @property bool|null $production_differs Whether that commit has another composer.lock than the main branch; null while that is not known, as for a lock file the host would not show. What was found for production is listed apart unless this is false.
 * @property string|null $security_updates What is done about advisories here, where that is not what the connection has done: see DependencyAudit::mode().
 * @property bool $security_update_asked A person asked for the pull request with the updates, where the setting opens none.
 * @property string|null $security_update_status How the pull request with the security updates stands: see SecurityUpdate.
 * @property int|null $security_update_pull_request
 * @property string|null $security_update_note
 * @property string|null $security_update_key The lock file and advisories the last attempt was made for.
 * @property CarbonInterface|null $security_update_at
 * @property bool|null $security_update_agent Where Composer finds no update that fits, Claude is asked to make one: see SecurityUpdate. Null follows the team's default.
 * @property string|null $security_update_agent_for The advisories Claude was last asked about, so it is asked once for them.
 * @property list<array{rule: string, state: string, period?: string}>|null $security_rule_violations What its main branch's composer.json does not set of the team's security rules: see SecurityRules.
 * @property CarbonInterface|null $security_rules_checked_at
 * @property string|null $security_rules_checked_for The team's rules that check was of: see SecurityRules::version().
 * @property int|null $security_rules_pull_request The pull request that sets them, once someone asked for one.
 * @property CarbonInterface|null $deleted_at
 */
class Repository extends Model
{
    /** @use HasFactory<RepositoryFactory> */
    use HasFactory;

    // Removed, it is kept with its history, and comes back when added again.
    use SoftDeletes;

    /** The tenant's secrets, read once for every client of this repository. */
    protected ?SecretFilter $secretFilter = null;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'reviews_from' => 'everyone',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reviews_enabled' => 'boolean',
            'reviews_from' => ReviewsFrom::class,
            'review_stack' => 'array',
            'review_available_providers' => 'array',
            'review_available_at' => 'datetime',
            'webhook_received_at' => 'datetime',
            'audited_at' => 'datetime',
            'production_deployed_at' => 'datetime',
            'production_differs' => 'boolean',
            'security_update_asked' => 'boolean',
            'security_update_agent' => 'boolean',
            'security_update_pull_request' => 'integer',
            'security_update_at' => 'datetime',
            'security_rule_violations' => 'array',
            'security_rules_checked_at' => 'datetime',
            'security_rules_pull_request' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Connection, $this>
     */
    public function integration(): BelongsTo
    {
        // Also a removed one: a removed repository's history still names its host.
        return $this->belongsTo(Connection::class, 'connection_id')->withTrashed();
    }

    /**
     * @return HasOne<ReviewSetting, $this>
     */
    public function reviewSetting(): HasOne
    {
        return $this->hasOne(ReviewSetting::class);
    }

    /**
     * @return HasMany<ReviewRun, $this>
     */
    public function reviewRuns(): HasMany
    {
        return $this->hasMany(ReviewRun::class);
    }

    /**
     * @return HasMany<ReviewRule, $this>
     */
    public function reviewRules(): HasMany
    {
        return $this->hasMany(ReviewRule::class);
    }

    /**
     * @return HasMany<OpenPullRequest, $this>
     */
    public function openPullRequests(): HasMany
    {
        return $this->hasMany(OpenPullRequest::class);
    }

    /**
     * @return HasMany<OpenFinding, $this>
     */
    public function openFindings(): HasMany
    {
        return $this->hasMany(OpenFinding::class);
    }

    /**
     * @return HasMany<RepositoryVulnerability, $this>
     */
    public function vulnerabilities(): HasMany
    {
        return $this->hasMany(RepositoryVulnerability::class);
    }

    /**
     * Whether what was found for production is told apart from the main branch:
     * unless the two were compared and run the same lock file.
     */
    public function listsProduction(): bool
    {
        return $this->production_commit !== null && $this->production_differs !== false;
    }

    /**
     * Its newest review, whatever came of it.
     *
     * @return HasOne<ReviewRun, $this>
     */
    public function latestReviewRun(): HasOne
    {
        return $this->hasOne(ReviewRun::class)->latestOfMany('started_at');
    }

    /**
     * Whether a push starts a review here by itself: the repository's own switch,
     * unless the team turned that off for every repository. A person still starts
     * one from the panel or with /review either way.
     */
    public function reviewsByThemselves(): bool
    {
        return $this->reviews_enabled && $this->tenant->reviews_on_push;
    }

    public function fullName(): string
    {
        return "{$this->workspace}/{$this->slug}";
    }

    public function driver(): SourceControlDriver
    {
        /** @var SourceControlDriver $driver */
        $driver = $this->integration->driver();

        return $driver;
    }

    public function runner(): ReviewRunner
    {
        return app(Runners::class)->get($this->runnerName());
    }

    /**
     * The runner this repository's reviews run on: its own choice, unless the
     * installation allows only others.
     */
    public function runnerName(): string
    {
        return app(Runners::class)->nameFor($this->review_runner);
    }

    /**
     * Whether Claude is asked for a security update Composer cannot make: the
     * repository's own choice, or else its team's.
     */
    public function asksClaudeForSecurityUpdates(): bool
    {
        return $this->security_update_agent ?? $this->tenant->security_update_agent;
    }

    public function sourceControl(): SourceControl
    {
        $client = $this->driver()->client($this);

        // Whatever the review writes on the host passes the tenant's secrets first:
        // it reads what anyone wrote on the pull request, and can be talked into
        // writing a key it can reach.
        // One not saved yet, as when its stack is looked up, is its connection's tenant's.
        $tenant = $this->getAttribute('tenant_id') ?? $this->integration->tenant_id;

        if ($client instanceof FiltersSecrets) {
            $this->secretFilter ??= SecretFilter::forTenant((int) $tenant);
            $client->keepingOut($this->secretFilter);
        }

        // A connection set to keep its reviews here reads through its client and
        // writes nothing, whatever its token may do.
        return $this->integration?->setting(ReadOnlyClient::SETTING) === ReadOnlyClient::READ ? new ReadOnlyClient($client) : $client;
    }
}
