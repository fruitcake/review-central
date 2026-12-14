<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BuildState;
use App\Exceptions\ActionRefused;
use App\Exceptions\RepositoryNotFound;
use App\Filament\App\Resources\Repositories\Pages\ViewRepository;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\RepositoryVulnerability;
use App\Models\Tenant;
use App\Models\User;
use App\Runners\Security\SecurityUpdate;
use App\SourceControl\ReadOnlyClient;
use App\SourceControl\ReadsBuilds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * How a user's repositories stand with the security advisories, as data: what
 * the last audit found on the main branch and in production, and what became of
 * the pull request with the updates, with its builds as its host has them now.
 * For whatever reads as the user outside the panel.
 */
class SecurityOverview
{
    /** The repositories the user works on, as My work has them. */
    public const MINE = 'mine';

    /** Every repository of the tenants the user is an admin of. */
    public const ALL = 'all';

    /** How the builds stand where the host kept part of them back and none of the rest failed. */
    public const INCOMPLETE = 'incomplete';

    /** Seconds a host's answer on a pull request and its builds is kept, so a list asked twice asks the hosts once. */
    protected const BUILDS_FOR = 120;

    /** Seconds a host that did not answer is not asked again. */
    protected const FAILED_FOR = 60;

    /** Seconds a list asks the hosts before the rest is told from what is kept: a slow host does not hold the advisories back. */
    protected const LIST_WAITS = 10;

    /** When this list stops asking the hosts; null for a repository that was named, which is always asked. */
    protected ?float $deadline = null;

    public function __construct(protected RepositoryAccess $access, protected RelevantRepositories $relevant, protected PullRequestFeedback $feedback) {}

    /**
     * The repositories whose lock files are audited, or that still have a pull
     * request with the updates to tell about.
     *
     * @param  string  $scope  MINE or ALL; a repository that is named is read whichever it is
     * @return array<int, array<string, mixed>>
     *
     * @throws RepositoryNotFound
     * @throws ActionRefused when all are asked for by someone who is an admin of none
     */
    public function list(User $user, string $scope = self::MINE, ?string $repository = null, ?string $tenant = null, ?int $connection = null): array
    {
        $this->deadline = filled($repository) ? null : microtime(true) + self::LIST_WAITS;

        $repositories = match (true) {
            filled($repository) => $this->access->scoped($user, $repository, $tenant, $connection),
            $scope === self::ALL => $this->managed($user, $tenant),
            default => $this->workedOn($user, $tenant),
        };

        return $repositories
            ->with(['tenant', 'integration', 'vulnerabilities'])
            ->orderBy('workspace')
            ->orderBy('slug')
            ->get()
            ->filter(fn (Repository $repository): bool => DependencyAudit::mode($repository) !== null || $repository->security_update_status !== null || $repository->security_rule_violations !== null)
            ->map(fn (Repository $repository): array => $this->describe($repository))
            ->values()
            ->all();
    }

    /**
     * The repositories of the tenants the user is an admin of, or of the one named.
     *
     * @return Builder<Repository>
     *
     * @throws ActionRefused
     */
    protected function managed(User $user, ?string $tenant): Builder
    {
        $tenants = $this->tenants($user, $tenant);

        // One that is named is refused by name; of several, those they manage are listed.
        if (filled($tenant)) {
            $tenants->each(fn (Tenant $named) => $this->access->mustManage($user, $named));
        }

        $managed = $tenants->filter(fn (Tenant $candidate): bool => $this->access->manages($user, $candidate));

        if ($managed->isEmpty()) {
            throw new ActionRefused('Only an admin of a tenant may list all its repositories. Leave `scope` out for the repositories you work on.');
        }

        return Repository::query()->whereIn('tenant_id', $managed->modelKeys());
    }

    /**
     * The repositories the user opened or was asked to review a pull request of.
     *
     * @return Builder<Repository>
     */
    protected function workedOn(User $user, ?string $tenant): Builder
    {
        $ids = $this->tenants($user, $tenant)->flatMap(fn (Tenant $candidate): array => $this->relevant->for($user, $candidate));

        return $this->access->repositories($user)->whereKey($ids->all());
    }

    /**
     * The user's tenants, or only the one named.
     *
     * @return EloquentCollection<int, Tenant>
     */
    protected function tenants(User $user, ?string $tenant): EloquentCollection
    {
        $tenants = $this->access->tenants($user);

        return filled($tenant) ? $tenants->where('slug', $tenant)->values() : $tenants;
    }

    /**
     * @return array<string, mixed>
     */
    protected function describe(Repository $repository): array
    {
        return array_filter([
            'repository' => $repository->fullName(),
            'tenant' => $repository->tenant->slug,
            'connection' => $repository->connection_id,
            // Null where the audit was turned off and a pull request is still told about.
            'mode' => DependencyAudit::mode($repository),
            'audited_at' => $repository->audited_at?->toIso8601String(),
            'production_commit' => $repository->production_commit,
            'advisories' => $this->advisories($repository),
            'update' => $this->update($repository),
            // What composer.json does not set of the team's security rules, as last checked against the rules as they are.
            'security_rules' => $repository->security_rule_violations === null || ! SecurityRules::current($repository) ? null : array_map(
                fn (array $violation): string => SecurityRules::describe($violation, $repository->tenant),
                $repository->security_rule_violations,
            ),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Each advisory once, worst first, with what the main branch and production
     * install of the package: the two can lock other versions, and require it for
     * other reasons. Production is left out where its lock file was not read.
     *
     * @return list<array<string, mixed>>
     */
    protected function advisories(Repository $repository): array
    {
        $productionRead = SecurityDigest::productionRead($repository);

        return array_values($repository->vulnerabilities
            ->groupBy(fn (RepositoryVulnerability $vulnerability): string => "{$vulnerability->package}|{$vulnerability->advisory_id}")
            ->map(function (Collection $rows) use ($productionRead): array {
                $main = $rows->firstWhere('target', RepositoryVulnerability::MAIN);
                $production = $rows->firstWhere('target', RepositoryVulnerability::PRODUCTION);
                // What the advisory says is the main branch's where it has one: that row is
                // of the last audit, and production's can be kept from an earlier one.
                /** @var RepositoryVulnerability $first */
                $first = $main ?? $rows->first();

                return array_filter([
                    'package' => $first->package,
                    'advisory' => $first->advisory_id,
                    'cve' => $first->cve,
                    'severity' => in_array($first->severity, ViewRepository::SEVERITIES, true) ? $first->severity : 'unknown',
                    'title' => $first->title,
                    'link' => $first->link,
                    'affected_versions' => $first->affected_versions,
                    'main' => self::installed($main),
                    // What was last found for the commit that is live stays its own until it is read again.
                    'production' => $production !== null || $productionRead ? self::installed($production) : null,
                ], fn (mixed $value): bool => $value !== null);
            })
            ->sortBy(fn (array $advisory): int => (int) array_search($advisory['severity'], ViewRepository::SEVERITIES, true))
            ->all());
    }

    /**
     * What one lock file installs of an affected package, or that it is not affected.
     *
     * @return array{affected: bool, version?: string, dev?: bool}
     */
    protected static function installed(?RepositoryVulnerability $found): array
    {
        return $found === null ? ['affected' => false] : ['affected' => true, 'version' => $found->version, 'dev' => $found->is_dev];
    }

    /**
     * What became of the pull request with the updates; null where none was asked for.
     *
     * @return array<string, mixed>|null
     */
    protected function update(Repository $repository): ?array
    {
        $status = $repository->security_update_status;

        if ($status === null) {
            return null;
        }

        $id = $repository->security_update_pull_request;
        // Also one the webhook said was merged or declined, which the updater only learns at the next audit.
        $record = $id === null ? null : OpenPullRequest::query()->withoutGlobalScope(OpenPullRequest::OPEN)->where(['repository_id' => $repository->getKey(), 'pull_request_id' => $id])->first();
        $recorded = $status === SecurityUpdate::OPEN ? $record?->closed_as : null;
        // One that was declined can be opened again on its host before the webhook
        // says so: a repository that was named is asked. Merged is for good.
        $asks = $status === SecurityUpdate::OPEN && $id !== null
            && ($recorded === null || ($recorded === OpenPullRequest::DECLINED && $this->deadline === null));
        $host = $asks ? $this->onHost($repository, $id, $record?->commit) : null;
        $closedAs = $host === null ? $recorded : $host['closed_as'];
        // The newest that reported: an attempt that still runs, failed or was never sent in leaves it standing.
        $run = $closedAs === null && $record !== null ? $this->feedback->latestRun($repository, $id) : null;

        return array_filter([
            'status' => $status,
            'pull_request' => $id,
            'closed_as' => $closedAs,
            'url' => $id === null ? null : rescue(fn (): string => $repository->sourceControl()->pullRequestUrl($id), null, false),
            // What Composer said where no update fits, or why it could not be made.
            'note' => $repository->security_update_note,
            'at' => $repository->security_update_at?->toIso8601String(),
            'builds' => $host['builds'] ?? null,
            'review' => $run === null ? null : array_filter([
                'id' => $run->uuid,
                'status' => $run->status,
                'result' => $run->result,
                'commit' => $run->commit,
                // Whether it is of the head the builds are of; left out where the host did not say which that is.
                'current' => is_string($host['head'] ?? null) && filled($run->commit) ? self::sameCommit($host['head'], (string) $run->commit) : null,
            ], fn (mixed $value): bool => $value !== null),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The pull request as its host has it now: merged or declined, or else the
     * builds of its head. One answer says both, so builds are never those of a
     * pull request that closed or of a head it moved on from. Null where the host
     * was not asked, in a list that already waited its share, or would not say.
     *
     * @param  string|null  $tracked  the head the webhook last told of
     * @return array{closed_as: string|null, head: string|null, builds: array<array-key, mixed>|null}|null
     */
    protected function onHost(Repository $repository, int $id, ?string $tracked = null): ?array
    {
        $key = "review.security-update.{$repository->getKey()}.{$id}";
        $kept = Cache::get($key);

        // In a list, what was kept is told again until the webhook tells of another
        // head than it did then. A repository that was named is always asked.
        if ($this->deadline !== null && $kept !== null) {
            if (! is_array($kept)) {
                return null;
            }

            // What was kept is read as what it should be, whatever the cache gave back.
            $answer = [
                'closed_as' => is_string($kept['closed_as'] ?? null) ? $kept['closed_as'] : null,
                'head' => is_string($kept['head'] ?? null) ? $kept['head'] : null,
                'builds' => is_array($kept['builds'] ?? null) ? $kept['builds'] : null,
            ];

            if (($kept['tracked'] ?? null) === $tracked) {
                return $answer;
            }
        }

        if ($this->late()) {
            return null;
        }

        $answer = rescue(fn (): ?array => $this->ask($repository, $id), null, false);

        // A host that fails is left alone for a while, so asking again is not waiting again.
        Cache::put($key, $answer === null ? false : $answer + ['tracked' => $tracked], $answer === null ? self::FAILED_FOR : self::BUILDS_FOR);

        return $answer;
    }

    /**
     * Whether this list has asked the hosts for as long as it does.
     */
    protected function late(): bool
    {
        return $this->deadline !== null && microtime(true) > $this->deadline;
    }

    /**
     * Whether two hashes name one commit, where either may be only its first characters.
     */
    protected static function sameCommit(string $one, string $other): bool
    {
        return $one !== '' && $other !== '' && (str_starts_with($one, $other) || str_starts_with($other, $one));
    }

    /**
     * Asks the host, a step at a time: a list that has waited its share by the
     * next step gives up on this one, and tells its advisories without it.
     *
     * @return array{closed_as: string|null, head: string|null, builds: array<array-key, mixed>|null}|null
     */
    protected function ask(Repository $repository, int $id): ?array
    {
        $client = $repository->sourceControl();
        // Also through a connection that only reads: this is reading.
        $host = $client instanceof ReadOnlyClient ? $client->inner() : $client;
        $pullRequest = $host->getPullRequest((string) $id);

        if ($pullRequest === null) {
            return null;
        }

        if (($pullRequest['state'] ?? null) !== 'OPEN') {
            return ['closed_as' => ($pullRequest['state'] ?? null) === 'MERGED' ? OpenPullRequest::MERGED : OpenPullRequest::DECLINED, 'head' => null, 'builds' => null];
        }

        $commit = $pullRequest['source']['commit']['hash'] ?? null;

        // Bitbucket names a pull request's head by the first characters of its hash.
        if (is_string($commit) && preg_match('/^[0-9a-f]{7,39}$/', $commit) === 1) {
            if ($this->late()) {
                return null;
            }

            $commit = $host->resolveCommit($commit);
        }

        if (! is_string($commit) || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            return ['closed_as' => null, 'head' => null, 'builds' => null];
        }

        if (! $host instanceof ReadsBuilds) {
            return ['closed_as' => null, 'head' => $commit, 'builds' => null];
        }

        if ($this->late()) {
            return null;
        }

        return ['closed_as' => null, 'head' => $commit, 'builds' => self::summary($host->builds($commit))];
    }

    /**
     * How the builds stand together, and each that did not succeed. Without a
     * failure among what was read, one that is not complete is said to be that:
     * what is missing may have failed.
     *
     * @param  array{builds: list<array{name: string, state: BuildState, url: string|null}>, complete: bool}  $read
     * @return array{state: string, count: int, complete: bool, not_successful: list<array{name: string, state: string, url: string|null}>}
     */
    protected static function summary(array $read): array
    {
        $builds = array_map(fn (array $build): array => ['name' => $build['name'], 'state' => $build['state']->value, 'url' => $build['url']], $read['builds']);
        $states = array_column($builds, 'state');

        return [
            'state' => match (true) {
                in_array(BuildState::Failed->value, $states, true) => BuildState::Failed->value,
                ! $read['complete'] => self::INCOMPLETE,
                $builds === [] => 'none',
                in_array(BuildState::InProgress->value, $states, true) => BuildState::InProgress->value,
                in_array(BuildState::Stopped->value, $states, true) => BuildState::Stopped->value,
                default => BuildState::Successful->value,
            },
            'count' => count($builds),
            'complete' => $read['complete'],
            'not_successful' => array_values(array_filter($builds, fn (array $build): bool => $build['state'] !== BuildState::Successful->value)),
        ];
    }
}
