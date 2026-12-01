<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ConnectionKind;
use App\Exceptions\ReviewTrialRefused;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Tenant;
use App\Runners\Container\Trial;
use App\Runners\DiffRunner;
use App\Runners\LocalRunner;
use App\Runners\Runners;
use App\SourceControl\PullRequestLink;
use Throwable;

/**
 * Tries a review on a pull request someone points at: open or merged, in a
 * repository that is set up here or not. The review is recorded and kept off the
 * pull request, so two setups can be compared on the same work.
 */
class ReviewTrial
{
    public function __construct(
        protected Runners $runners,
        protected RepositorySetup $setup,
        protected DiffRunner $diff,
    ) {}

    /**
     * @param  array{runner?: string|null, provider?: string|null, model?: string|null, effort?: string|null, verify?: bool|null, ignore_existing?: bool, modules?: array<string, bool>|null, commit?: string|null}  $options
     *
     * @throws ReviewTrialRefused
     */
    public function start(Tenant $tenant, string $url, array $options = []): Repository
    {
        return $this->begin($tenant, $url, $options)['repository'];
    }

    /**
     * The same as start(), and the build the trial runs as, to find its run by.
     *
     * @param  array{runner?: string|null, provider?: string|null, model?: string|null, effort?: string|null, verify?: bool|null, ignore_existing?: bool, modules?: array<string, bool>|null, commit?: string|null}  $options
     * @return array{repository: Repository, build: int}
     *
     * @throws ReviewTrialRefused
     */
    public function begin(Tenant $tenant, string $url, array $options = []): array
    {
        $link = PullRequestLink::parse($url);

        if ($link === null) {
            throw new ReviewTrialRefused('That is not the address of a pull request on Bitbucket or GitHub, such as https://bitbucket.org/workspace/repository/pull-requests/12 or https://github.com/owner/repository/pull/12.');
        }

        $connection = $this->connection($tenant, $link);
        $repository = $this->repository($tenant, $connection, $link);

        // The runner asked for, else the repository's. A reviewer or parts of the
        // review asked for run on a runner that has them: the diff has neither.
        $asked = filled($options['runner'] ?? null) ? (string) $options['runner'] : null;
        $own = $repository->runnerName();

        // A trial waits for no machine: a repository on its team's own machines
        // is tried on the runner that takes over from them.
        if ($own === LocalRunner::NAME) {
            $own = app(LocalRunner::class)->fallbackName() ?? $own;
        }
        $needsReviewer = filled($options['provider'] ?? null) || filled($options['modules'] ?? null);
        $runner = $asked ?? ($needsReviewer && $own === DiffRunner::NAME ? null : $own);
        $fromDiff = $runner === DiffRunner::NAME;

        if ($fromDiff && filled($options['modules'] ?? null)) {
            throw new ReviewTrialRefused('The diff alone has no OpenCodeReview, scan, floor guard, extra passes or second check to turn on or off. Run it on Docker or a Cloudflare sandbox instead.');
        }
        $container = $fromDiff ? null : $this->runners->containerFor($runner);

        if ($fromDiff && ! $this->diff->available()) {
            throw new ReviewTrialRefused('Reviewing from the diff alone is turned off on this installation.');
        }

        if ($container !== null && ! $container->available()) {
            throw new ReviewTrialRefused('Trying a pull request with a reviewer needs Docker or a Cloudflare sandbox, and neither is set up on this installation. "The diff alone" needs neither.');
        }

        try {
            $pullRequest = $repository->sourceControl()->getPullRequest((string) $link->id);
        } catch (Throwable $exception) {
            throw new ReviewTrialRefused("{$connection->name} could not read the pull request: {$exception->getMessage()}", previous: $exception);
        }

        if ($pullRequest === null) {
            throw new ReviewTrialRefused("{$connection->name} finds no pull request {$link->id} in {$link->workspace}/{$link->slug}.");
        }

        // Its branch is in another repository, which a clone of this one has not got.
        // GitHub keeps every pull request's head in the repository itself as well.
        $fork = ! $fromDiff && ($pullRequest['from_fork'] ?? false) === true && ($pullRequest['state'] ?? null) === 'OPEN';

        if ($fork && $link->host !== PullRequestLink::GITHUB) {
            throw new ReviewTrialRefused('This pull request comes from a fork, and it is still open: its branch is not in the repository to clone. Try it from the diff alone, or once it is merged.');
        }

        $branch = $pullRequest['source']['branch']['name'] ?? null;
        $destination = $pullRequest['destination']['branch']['name'] ?? null;

        if (! is_string($branch) || $branch === '' || ! is_string($destination) || $destination === '') {
            throw new ReviewTrialRefused('The pull request does not say which branches it is between.');
        }

        $commit = $this->earlierCommit($repository, $pullRequest, $options, $fromDiff, $fork);

        $trial = new Trial(
            pullRequestId: $link->id,
            destination: $destination,
            mergeCommit: $this->mergeCommit($pullRequest, $fromDiff),
            provider: $fromDiff ? null : ($options['provider'] ?? null),
            model: $options['model'] ?? null,
            effort: $options['effort'] ?? null,
            verify: $options['verify'] ?? null,
            ignoreExisting: $options['ignore_existing'] ?? true,
            sandbox: $container?->name(),
            pullRef: $fork ? "pull/{$link->id}/head" : null,
            modules: $fromDiff ? null : ($options['modules'] ?? null),
            commit: $commit,
        );

        // Only now: a pull request that cannot be tried leaves no repository behind.
        $repository->save();
        $title = is_string($pullRequest['title'] ?? null) ? $pullRequest['title'] : null;
        $build = $container === null
            ? $this->diff->startTrial($repository, $branch, $trial, $title)
            : $container->startTrial($repository, $branch, $trial, $title);

        return ['repository' => $repository, 'build' => $build];
    }

    /**
     * The commit of an open pull request's branch the trial reviews, its head or an
     * earlier one, or null for the branch as it is when it starts.
     *
     * @param  array<string, mixed>  $pullRequest
     * @param  array{commit?: string|null, ignore_existing?: bool}  $options
     *
     * @throws ReviewTrialRefused
     */
    protected function earlierCommit(Repository $repository, array $pullRequest, array $options, bool $fromDiff, bool $fork): ?string
    {
        $asked = $options['commit'] ?? null;

        if (! filled($asked)) {
            return null;
        }

        $asked = strtolower(trim((string) $asked));
        $head = (string) ($pullRequest['source']['commit']['hash'] ?? '');

        if (preg_match('/^[0-9a-f]{7,40}$/', $asked) !== 1) {
            throw new ReviewTrialRefused("{$asked} is not a commit hash.");
        }

        if (($pullRequest['state'] ?? null) !== 'OPEN') {
            throw new ReviewTrialRefused('Only an open pull request is reviewed at an earlier commit: a merged one is reviewed as it went in.');
        }

        // The head now, which a push before the trial starts can move: it is kept, so
        // the trial still reviews it.
        $isHead = $head !== '' && ReviewContext::isSameCommit($asked, $head);

        // A fork's head is cloned through the host's ref for it, which moves with it.
        if ($isHead && $fork) {
            return null;
        }

        if ($fromDiff && ! $isHead) {
            throw new ReviewTrialRefused('The diff alone reads the pull request\'s diff as it is now, so it cannot review an earlier commit. Run it on Docker or a Cloudflare sandbox instead.');
        }

        if ($fork) {
            throw new ReviewTrialRefused('This pull request comes from a fork, whose earlier commits are not in the repository to clone.');
        }

        // What was said on the pull request since was said about later code.
        if (! $isHead && ($options['ignore_existing'] ?? true) === false) {
            throw new ReviewTrialRefused('A review of an earlier commit cannot read what is on the pull request, which was said about later code. Review it as though nobody had.');
        }

        try {
            $resolved = $repository->sourceControl()->resolveCommit($asked);
        } catch (Throwable $exception) {
            throw new ReviewTrialRefused("Commit {$asked} could not be looked up: {$exception->getMessage()}", previous: $exception);
        }

        if ($resolved === null) {
            throw new ReviewTrialRefused("The repository has no commit {$asked}, or no longer has it after a force push.");
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     *
     * @throws ReviewTrialRefused
     */
    protected function mergeCommit(array $pullRequest, bool $fromDiff = false): ?string
    {
        $state = $pullRequest['state'] ?? null;

        if ($state === 'OPEN') {
            return null;
        }

        $merged = $pullRequest['merge_commit']['hash'] ?? null;

        if ($state !== 'MERGED' || ! is_string($merged) || $merged === '') {
            throw new ReviewTrialRefused('Only an open or a merged pull request can be tried: a declined one has no commit left to review.');
        }

        $head = $pullRequest['source']['commit']['hash'] ?? null;

        // Merged without a commit of its own, the last commit says nothing about
        // where the pull request began. The host still has the pull request's
        // diff, so a review from the diff alone needs no such commit.
        if (! $fromDiff && is_string($head) && $head !== '' && ReviewContext::isSameCommit($merged, $head)) {
            throw new ReviewTrialRefused('This pull request was merged by fast-forward, which leaves no merge commit to tell its changes from. It cannot be tried yet.');
        }

        // Rebased onto the branch, its commits went in one by one and the "merge"
        // is only the last of them. The diff on the host is still the whole.
        if (! $fromDiff && ($pullRequest['merge_commit']['rebased'] ?? false) === true) {
            throw new ReviewTrialRefused('This pull request was merged by rebase, so its commits went in one by one and no single commit holds its changes. Try it with "The diff alone".');
        }

        return $merged;
    }

    /**
     * The connection that reads the pull request: one of its host for its
     * workspace or owner. A public repository on GitHub needs none of the
     * tenant's own, so a connection for any of them is made when there is none.
     *
     * @throws ReviewTrialRefused
     */
    protected function connection(Tenant $tenant, PullRequestLink $link): Connection
    {
        $connections = $tenant->connections()
            ->where('kind', ConnectionKind::SourceControl)
            ->where('driver', $link->host)
            ->oldest('id')
            ->get();

        $connection = $connections->first(fn (Connection $connection): bool => strcasecmp((string) $connection->setting('workspace'), $link->workspace) === 0)
            // One for any public repository of the host, where the host has those.
            ?? ($link->host === PullRequestLink::GITHUB ? $connections->first(fn (Connection $connection): bool => $connection->setting('workspace') === null) : null);

        if ($connection === null && $link->host === PullRequestLink::GITHUB) {
            return $tenant->connections()->create([
                'kind' => ConnectionKind::SourceControl, 'driver' => PullRequestLink::GITHUB,
                'name' => 'GitHub (public repositories)', 'credentials' => [], 'settings' => [],
            ]);
        }

        if ($connection === null) {
            throw new ReviewTrialRefused("No source control connection here is for the workspace {$link->workspace}. Add one under Source control first.");
        }

        return $connection;
    }

    /**
     * The repository as it is set up here, or a new one that reviews nothing on
     * its own. Not saved yet.
     */
    protected function repository(Tenant $tenant, Connection $connection, PullRequestLink $link): Repository
    {
        // A removed one too: it comes back for the trial, with its history, and
        // reviews nothing by itself until someone turns that on again.
        $repository = $tenant->repositories()
            ->withTrashed()
            ->where('connection_id', $connection->getKey())
            // As it was saved: with the connection's own workspace, which may be
            // written otherwise than in the address.
            ->where('workspace', (string) ($connection->setting('workspace') ?? $link->workspace))
            ->where('slug', $link->slug)
            ->first();

        // Not saved yet: start() saves it once the trial is accepted, so one that
        // is refused leaves it removed.
        if ($repository?->trashed()) {
            $repository->forceFill(['deleted_at' => null, 'reviews_enabled' => false]);
        }

        if ($repository !== null) {
            return $repository;
        }

        $repository = new Repository($this->setup->complete([
            'tenant_id' => $tenant->getKey(),
            'connection_id' => $connection->getKey(),
            'workspace' => $link->workspace,
            'slug' => $link->slug,
            'reviews_enabled' => false,
        ], $connection));

        return $repository->setRelation('integration', $connection)->setRelation('tenant', $tenant);
    }
}
