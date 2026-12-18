<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * The open pull requests of a user's repositories, each with whose turn it is,
 * as data: the overview's list, for whatever reads as the user outside the panel.
 */
class PullRequestOverview
{
    /** Open pull requests read at a time while a list is filled. */
    public const CHUNK = 100;

    /** Who a list can be narrowed to. */
    public const MINE = 'mine';

    public const MY_TURN = 'my-turn';

    /** Narrowing by review: never reviewed, or not reviewed at the current head. */
    public const UNREVIEWED = 'none';

    public const BEHIND = 'behind';

    /**
     * @param  Builder<Repository>  $repositories
     * @param  string|null  $only  MINE for those the user opened, MY_TURN for those waiting for them
     * @param  array{repository?: string|null, review?: string|null, updated_since?: CarbonInterface|null, updated_before?: CarbonInterface|null, opened_since?: CarbonInterface|null, opened_before?: CarbonInterface|null}  $filters  see PullRequestsTool
     * @return array<int, array<string, mixed>>
     */
    public function list(User $user, Builder $repositories, ?string $only = null, int $limit = 50, array $filters = []): array
    {
        $rows = collect();
        $search = trim((string) ($filters['repository'] ?? ''));
        $review = $filters['review'] ?? null;

        // Newest first, a chunk at a time, until the limit is reached: who someone is
        // on a host, and what the newest review was of, are matched here, not in the database.
        OpenPullRequest::query()
            ->with('repository.tenant')
            ->whereIn('repository_id', $search === '' ? $repositories->select('id') : $this->named($repositories, $search))
            ->when($filters['updated_since'] ?? null, fn (Builder $query, CarbonInterface $at) => $this->changed($query, '>=', $at))
            ->when($filters['updated_before'] ?? null, fn (Builder $query, CarbonInterface $at) => $this->changed($query, '<', $at))
            ->when($filters['opened_since'] ?? null, fn (Builder $query, CarbonInterface $at) => $query->where('opened_at', '>=', $at->toImmutable()->utc()))
            ->when($filters['opened_before'] ?? null, fn (Builder $query, CarbonInterface $at) => $query->where('opened_at', '<', $at->toImmutable()->utc()))
            ->latest('updated_at')
            ->latest('id')
            ->chunk(min(max($limit, 20), self::CHUNK), function (Collection $records) use ($user, $only, $review, $limit, $rows): bool {
                $attempts = $this->latestAttempts($records);
                // An attempt that failed reviewed nothing: whether there is a review, and of
                // which commit, is read from the newest that reported.
                $reviews = $this->latestAttempts($records, reported: true);

                foreach ($records as $record) {
                    $key = "{$record->repository_id}:{$record->pull_request_id}";
                    $run = $attempts->get($key);
                    $reviewed = $reviews->get($key);
                    $turn = PullRequestTurn::of($record, $run, lookUp: false);
                    $current = $reviewed !== null && $record->commit !== null && ReviewContext::isSameCommit($reviewed->commit, $record->commit);
                    $row = ['record' => $record, 'turn' => $turn, 'mine' => $user->isOnHost($record->authorPerson()), 'my_turn' => $turn->isFor($user), 'run' => $run, 'current' => $current];

                    if (match ($only) {
                        self::MINE => $row['mine'],
                        self::MY_TURN => $row['my_turn'],
                        default => true,
                    } && match ($review) {
                        self::UNREVIEWED => $reviewed === null,
                        // Never reviewed counts too: its head has no review either.
                        self::BEHIND => ! $current,
                        default => true,
                    }) {
                        $rows->push($row);
                    }

                    if ($rows->count() >= $limit) {
                        return false;
                    }
                }

                return true;
            });

        return $rows
            ->map(fn (array $row): array => array_filter([
                'repository' => $row['record']->repository->fullName(),
                'tenant' => $row['record']->repository->tenant->slug,
                'id' => $row['record']->pull_request_id,
                'title' => $row['record']->title,
                'author' => $row['record']->author,
                'branch' => $row['record']->branch,
                'draft' => $row['record']->draft ?: null,
                // As last asked, by the nightly sync or a read of its feedback.
                'conflicts' => MergeState::current($row['record']),
                'opened_at' => $row['record']->opened_at?->toIso8601String(),
                'updated_at' => $this->changedAt($row['record'])?->toIso8601String(),
                'mine' => $row['mine'],
                'turn' => [
                    'who' => $row['turn']->role,
                    'people' => array_values(array_filter(array_map(fn (array $person): ?string => $person['name'] ?? $person['nickname'] ?? null, $row['turn']->people))),
                    'action' => $row['turn']->action,
                    'reason' => $row['turn']->reason,
                    'yours' => $row['my_turn'],
                ],
                'review' => $row['run'] === null ? null : array_filter([
                    'id' => $row['run']->uuid,
                    'status' => $row['run']->status,
                    'result' => $row['run']->result,
                    'open_findings' => $row['run']->openFindings(),
                    // Whether a review that reported is of the newest commit.
                    'current' => $row['current'],
                ], fn (mixed $value): bool => $value !== null),
            ], fn (mixed $value): bool => $value !== null))
            ->values()
            ->all();
    }

    /**
     * The ids of the repositories whose name holds a text: "shop" finds acme/shop and
     * acme/shop-api, and "me/sh" a slug starting with "sh" in a workspace ending in
     * "me". Matched here rather than with LIKE, where an underscore is any character
     * and SQLite folds only ASCII letters: a user has tens of repositories, not more.
     *
     * @param  Builder<Repository>  $repositories
     * @return array<int, int>
     */
    protected function named(Builder $repositories, string $search): array
    {
        $search = mb_strtolower($search);

        return $repositories->clone()->get(['repositories.id', 'workspace', 'slug', 'name'])
            ->filter(function (Repository $repository) use ($search): bool {
                $workspace = mb_strtolower((string) $repository->workspace);
                $slug = mb_strtolower((string) $repository->slug);

                if (str_contains($search, '/')) {
                    [$end, $start] = explode('/', $search, 2);

                    return str_ends_with($workspace, $end) && str_starts_with($slug, $start);
                }

                return str_contains($workspace, $search) || str_contains($slug, $search) || str_contains(mb_strtolower((string) $repository->name), $search);
            })
            ->map(fn (Repository $repository): int => (int) $repository->getKey())
            ->values()
            ->all();
    }

    /**
     * Narrows to those that last changed before or since a time: on their host where
     * it said when, which a note or a check written here does not move; else when
     * they were last saved here.
     *
     * @param  Builder<OpenPullRequest>  $query
     * @return Builder<OpenPullRequest>
     */
    protected function changed(Builder $query, string $operator, CarbonInterface $at): Builder
    {
        $at = $at->toImmutable()->utc();

        return $query->where(fn (Builder $query) => $query
            // Kept as a UTC string that sorts as it reads: see ReviewRequest::timestamp().
            ->where(fn (Builder $host) => $host->whereNotNull('source_updated_on')->where('source_updated_on', $operator, $at->format('Y-m-d\\TH:i:s.u')))
            ->orWhere(fn (Builder $here) => $here->whereNull('source_updated_on')->where('updated_at', $operator, $at)));
    }

    /**
     * When it last changed, as the filters read it.
     */
    protected function changedAt(OpenPullRequest $record): ?CarbonInterface
    {
        return $record->source_updated_on !== null ? Carbon::parse($record->source_updated_on, 'UTC') : $record->updated_at;
    }

    /**
     * The newest attempt at reviewing each of these pull requests, or with
     * `reported` the newest review that reported, by "repository id:pull request id". The history is read without its findings to pick the
     * newest of each, and only those are read whole.
     *
     * @param  Collection<int, OpenPullRequest>  $records
     * @return SupportCollection<string, ReviewRun>
     */
    protected function latestAttempts(Collection $records, bool $reported = false): SupportCollection
    {
        if ($records->isEmpty()) {
            return collect();
        }

        $history = ReviewRun::query()
            ->select(['id', 'repository_id', 'pull_request_id'])
            // These pull requests exactly, not every pairing of their repositories and numbers.
            ->where(function (Builder $query) use ($records): void {
                foreach ($records as $record) {
                    $query->orWhere(fn (Builder $pair) => $pair->where('repository_id', $record->repository_id)->where('pull_request_id', $record->pull_request_id));
                }
            })
            ->when(
                $reported,
                fn (Builder $query) => $query->whereIn('status', PullRequestFeedback::REPORTED),
                fn (Builder $query) => $query->whereNotIn('status', PullRequestFeedback::NO_ATTEMPT),
            )
            ->where('custom', false)
            ->latest('started_at')
            ->toBase()
            ->get();
        $newest = [];

        // Newest first, so the first of each pull request is its newest.
        foreach ($history as $run) {
            $newest["{$run->repository_id}:{$run->pull_request_id}"] ??= (int) $run->id;
        }

        $runs = ReviewRun::query()
            ->select(['id', 'uuid', 'repository_id', 'pull_request_id', 'status', 'result', 'commit', 'findings', 'manual_review', 'custom', 'started_at'])
            ->whereKey(array_values($newest))
            ->get()
            ->keyBy('id');

        return collect($newest)->map(fn (int $id): ?ReviewRun => $runs->get($id))->filter();
    }

    /**
     * The user's repositories, each with how its reviews are set up and its last.
     *
     * @param  Builder<Repository>  $repositories
     * @return array<int, array<string, mixed>>
     */
    public function repositories(Builder $repositories): array
    {
        return $repositories
            ->with(['tenant', 'integration', 'latestReviewRun' => fn ($query) => $query->select(['review_runs.id', 'review_runs.uuid', 'review_runs.repository_id', 'review_runs.pull_request_id', 'review_runs.status', 'review_runs.result', 'review_runs.started_at'])])
            ->withCount('openPullRequests')
            ->orderBy('workspace')
            ->orderBy('slug')
            ->get()
            ->map(function (Repository $repository): array {
                $last = $repository->latestReviewRun;

                return array_filter([
                    'repository' => $repository->fullName(),
                    'tenant' => $repository->tenant->slug,
                    'host' => $repository->integration->name,
                    'connection' => $repository->connection_id,
                    'reviews_enabled' => $repository->reviewsByThemselves(),
                    'open_pull_requests' => $repository->open_pull_requests_count,
                    'last_review' => $last === null ? null : array_filter([
                        'id' => $last->uuid,
                        'pull_request_id' => $last->pull_request_id,
                        'status' => $last->status,
                        'result' => $last->result,
                        'started_at' => $last->started_at->toIso8601String(),
                    ], fn (mixed $value): bool => $value !== null),
                ], fn (mixed $value): bool => $value !== null);
            })
            ->all();
    }
}
