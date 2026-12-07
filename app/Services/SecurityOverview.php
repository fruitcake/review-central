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

    /** Seconds a host's answer on a commit's builds is kept, so a list asked twice asks the hosts once. */
    protected const BUILDS_FOR = 120;

    public function __construct(protected RepositoryAccess $access, protected RelevantRepositories $relevant) {}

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
            ->filter(fn (Repository $repository): bool => DependencyAudit::mode($repository) !== null || $repository->security_update_status !== null)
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
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Each advisory once, worst first, with where it is found. Whether production
     * has it is left out where production's lock file was not read.
     *
     * @return list<array<string, mixed>>
     */
    protected function advisories(Repository $repository): array
    {
        $productionRead = SecurityDigest::productionRead($repository);

        return array_values($repository->vulnerabilities
            ->groupBy(fn (RepositoryVulnerability $vulnerability): string => "{$vulnerability->package}|{$vulnerability->advisory_id}")
            ->map(function (Collection $rows) use ($productionRead): array {
                /** @var RepositoryVulnerability $first */
                $first = $rows->firstWhere('target', RepositoryVulnerability::MAIN) ?? $rows->first();
                $targets = $rows->pluck('target');

                return array_filter([
                    'package' => $first->package,
                    'version' => $first->version,
                    'dev' => $first->is_dev ?: null,
                    'advisory' => $first->advisory_id,
                    'cve' => $first->cve,
                    'severity' => in_array($first->severity, ViewRepository::SEVERITIES, true) ? $first->severity : 'unknown',
                    'title' => $first->title,
                    'link' => $first->link,
                    'affected_versions' => $first->affected_versions,
                    'main' => $targets->contains(RepositoryVulnerability::MAIN),
                    // What was last found for the commit that is live stays its own until it is read again.
                    'production' => $targets->contains(RepositoryVulnerability::PRODUCTION) ? true : ($productionRead ? false : null),
                ], fn (mixed $value): bool => $value !== null);
            })
            ->sortBy(fn (array $advisory): int => (int) array_search($advisory['severity'], ViewRepository::SEVERITIES, true))
            ->all());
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
        $open = $status === SecurityUpdate::OPEN && $id !== null;
        $record = $open ? OpenPullRequest::query()->where(['repository_id' => $repository->getKey(), 'pull_request_id' => $id])->first() : null;
        $run = $record?->latestRun();

        return array_filter([
            'status' => $status,
            'pull_request' => $id,
            'url' => $id === null ? null : rescue(fn (): string => $repository->sourceControl()->pullRequestUrl($id), null, false),
            // What Composer said where no update fits, or why it could not be made.
            'note' => $repository->security_update_note,
            'at' => $repository->security_update_at?->toIso8601String(),
            'builds' => $open ? $this->builds($repository, $id, $record) : null,
            'review' => $run === null ? null : array_filter(['id' => $run->uuid, 'status' => $run->status, 'result' => $run->result], fn (mixed $value): bool => $value !== null),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The builds of the pull request's head, as its host has them now: how they
     * stand together, and each that did not succeed. Null where the host has
     * none to read or would not say.
     *
     * @return array{state: string, count: int, not_successful: list<array{name: string, state: string, url: string|null}>}|null
     */
    protected function builds(Repository $repository, int $id, ?OpenPullRequest $record): ?array
    {
        $client = rescue(fn () => $repository->sourceControl(), null, false);
        // Also through a connection that only reads: this is reading.
        $host = $client instanceof ReadOnlyClient ? $client->inner() : $client;

        if (! $host instanceof ReadsBuilds) {
            return null;
        }

        return rescue(function () use ($repository, $id, $record, $host): ?array {
            // The head as the webhook last told of it, or else as the host has it.
            $commit = $record->commit ?? ($host->getPullRequest((string) $id)['source']['commit']['hash'] ?? null);

            if (! is_string($commit) || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
                return null;
            }

            // Only an answer is kept: a host that fails is asked again the next time.
            return Cache::remember("review.builds.{$repository->getKey()}.{$commit}", self::BUILDS_FOR, function () use ($host, $commit): array {
                $builds = array_map(fn (array $build): array => ['name' => $build['name'], 'state' => $build['state']->value, 'url' => $build['url']], $host->builds($commit));
                $states = array_column($builds, 'state');

                return [
                    'state' => match (true) {
                        $builds === [] => 'none',
                        in_array(BuildState::Failed->value, $states, true) => BuildState::Failed->value,
                        in_array(BuildState::InProgress->value, $states, true) => BuildState::InProgress->value,
                        in_array(BuildState::Stopped->value, $states, true) => BuildState::Stopped->value,
                        default => BuildState::Successful->value,
                    },
                    'count' => count($builds),
                    'not_successful' => array_values(array_filter($builds, fn (array $build): bool => $build['state'] !== BuildState::Successful->value)),
                ];
            });
        }, null, false);
    }
}
