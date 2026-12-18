<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FindingVerdictKind;
use App\Models\FindingVerdict;
use App\Models\OpenPullRequest;
use App\Models\Repository;
use App\Models\ReviewClassification;
use App\Models\ReviewRating;
use App\Models\ReviewRun;
use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * How the reviews of the whole installation did, for a platform admin improving
 * them: what they cost, what they found, how those findings ended and what the
 * teams said of them, grouped by whatever might explain the difference.
 *
 * A finding is one id in one series of a pull request's reviews: a follow-up
 * review carries the ids of the one before, so F1 on the third review is the F1
 * of the first. A review that numbers from scratch, such as one a connection
 * keeps in Review Central, starts a series of its own; a trial and a security
 * review of their own are a series each. A finding belongs to the review that
 * first reported it in its series, so a model is judged on what it found rather
 * than on what it carried forward. How it ended is the last status reported for
 * it in its series, also after the period. The teams' word on it is each
 * person's latest verdict and latest fair or unfair on a rating, on any review of
 * its series.
 */
class ReviewAnalysis
{
    /** What a summary can be grouped by: a property of the review. */
    public const RUN_GROUPS = ['variant', 'agent', 'model', 'effort', 'provider', 'tenant', 'repository', 'instructions_version', 'complexity', 'day', 'week', 'month'];

    /** What a summary can be grouped by: a property of the finding, which has no cost of its own. */
    public const FINDING_GROUPS = ['category', 'severity', 'confidence'];

    /** Runs that ended without a review, whose cost bought nothing. */
    public const FAILED = [ReviewRun::STATUS_FAILED, ReviewRun::STATUS_TIMEOUT];

    /** Runs that are no attempt (yet): skipped, restarted, stopped, or waiting to start. */
    public const NOT_STARTED = [...PullRequestFeedback::NO_ATTEMPT, ReviewRun::STATUS_QUEUED, ReviewRun::STATUS_PENDING];

    /** Statuses only a review that carried the one before reports. */
    protected const CARRIED = ['open', 'fixed', 'outdated', 'unreported'];

    /** The longest period one question reads. */
    public const MAX_DAYS = 366;

    /** How many pull requests' histories are read at a time. */
    protected const BATCH = 25;

    /**
     * The reviews of a period with the filters, grouped, with their cost, findings
     * and how those were judged.
     *
     * @param  array<string, mixed>  $filters  see self::runs()
     * @return array<string, mixed>
     */
    public function stats(array $filters, string $groupBy): array
    {
        if (! in_array($groupBy, [...self::RUN_GROUPS, ...self::FINDING_GROUPS], true)) {
            throw new InvalidArgumentException('`group_by` is one of: '.implode(', ', [...self::RUN_GROUPS, ...self::FINDING_GROUPS]).'.');
        }

        $runs = $this->runs($filters);
        $byFinding = in_array($groupBy, self::FINDING_GROUPS, true);
        $complexity = $groupBy === 'complexity' ? $this->complexities($runs) : [];
        $tenants = $groupBy === 'tenant' ? Tenant::query()->whereIn('id', $runs->pluck('tenant_id')->unique())->pluck('slug', 'id')->all() : [];

        $groups = [];

        if (! $byFinding) {
            foreach ($runs as $run) {
                $key = $this->runGroup($run, $groupBy, $complexity, $tenants);
                $groups[$key] ??= $this->emptyGroup();
                $this->addRun($groups[$key], $run);
            }
        }

        foreach ($this->findings($runs) as $finding) {
            $key = $byFinding
                ? (string) $finding[$groupBy]
                : $this->runGroup($finding['run'], $groupBy, $complexity, $tenants);

            $groups[$key] ??= $this->emptyGroup();
            $this->addFinding($groups[$key], $finding);
        }

        $rows = collect($groups)
            ->map(fn (array $group, string|int $key): array => ['group' => (string) $key] + $this->summarise($group, ! $byFinding))
            ->sortByDesc(fn (array $row): float => $byFinding ? (float) $row['findings']['raised'] : (float) ($row['reviews']['attempts'] ?? 0))
            ->values()
            ->all();

        return [
            'period' => $this->period($filters),
            'group_by' => $groupBy,
            'definitions' => self::definitions(),
            'total' => ['group' => 'all'] + $this->summarise(array_reduce($groups, fn (array $all, array $group): array => $this->merge($all, $group), $this->emptyGroup()), ! $byFinding),
            'groups' => $rows,
        ];
    }

    /**
     * The findings of a period one by one, with how they ended and what was said of
     * them: to read what the false positives and nitpicks have in common.
     *
     * @param  array<string, mixed>  $filters  see self::runs(), and `verdict`, `reason`, `outcome`, `category`, `severity`
     * @return array<string, mixed>
     */
    public function judgedFindings(array $filters, int $limit): array
    {
        $matching = collect($this->findings($this->runs($filters)))
            ->filter(fn (array $finding): bool => $this->matches($finding, $filters))
            ->sortByDesc(fn (array $finding): array => [$finding['run']->started_at->getTimestamp(), $finding['run']->id]);

        return [
            'period' => $this->period($filters),
            'matching' => $matching->count(),
            'findings' => $matching->take($limit)->map(fn (array $finding): array => array_filter([
                'repository' => $this->repositoryName($finding['run']),
                'pull_request_id' => $finding['run']->pull_request_id,
                'id' => $finding['id'],
                'title' => $finding['title'],
                'category' => $finding['category'],
                'severity' => $finding['severity'],
                'confidence' => $finding['confidence'],
                'path' => $finding['path'],
                'details' => $finding['details'],
                'follows_up' => $finding['follows_up'],
                'outcome' => $finding['outcome'],
                'verdicts' => $finding['verdicts'],
                'rated_fair' => $finding['fair'] ?: null,
                'rated_unfair' => $finding['unfair'] ?: null,
                'raised_by' => [
                    'review' => $finding['run']->uuid,
                    'at' => $finding['run']->started_at->toIso8601String(),
                    'agent' => $finding['run']->agent,
                    'model' => $finding['run']->model,
                    'effort' => $finding['run']->effort,
                    'custom' => $finding['run']->custom ?: null,
                ],
            ], fn (mixed $value): bool => $value !== null && $value !== []))->values()->all(),
        ];
    }

    /**
     * Pull requests that took many reviews: how many, at what cost, how many
     * findings each round raised and how long the chains of follow-up findings got.
     * Only the pull request's own reviews: trials are not rounds.
     *
     * @param  array<string, mixed>  $filters  see self::runs()
     * @return array<string, mixed>
     */
    public function rounds(array $filters, int $minimum, int $limit): array
    {
        $runs = $this->runs([...$filters, 'include_custom' => false])->filter(fn (ReviewRun $run): bool => $run->pull_request_id !== null);
        $findings = collect($this->findings($runs))->groupBy('pull_request');
        $titles = $this->titles($runs);

        $rows = $runs
            ->groupBy(fn (ReviewRun $run): string => "{$run->repository_id}:{$run->pull_request_id}")
            ->map(function (Collection $own, string $key) use ($findings, $titles): array {
                $reported = $own->filter(fn (ReviewRun $run): bool => in_array($run->status, PullRequestFeedback::REPORTED, true))->sortBy([['started_at', 'asc'], ['id', 'asc']]);
                $raised = $findings->get($key, collect());
                $byRun = $raised->countBy(fn (array $finding): int => $finding['run']->id);
                $last = $reported->last();

                return [
                    'repository' => $this->repositoryName($own->first()),
                    'pull_request_id' => $own->first()->pull_request_id,
                    'title' => $titles[$key] ?? null,
                    'reviews' => $reported->count(),
                    'attempts' => $own->count(),
                    'cost' => round($own->sum(fn (ReviewRun $run): float => $this->cost($run)), 2),
                    'unpriced_attempts' => $own->filter(fn (ReviewRun $run): bool => $this->unpriced($run))->count() ?: null,
                    'raised_per_review' => $reported->map(fn (ReviewRun $run): int => $byRun[$run->id] ?? 0)->values()->all(),
                    'longest_follow_up_chain' => $this->longestChain($raised),
                    'outcomes' => $raised->countBy('outcome')->all(),
                    'dismissed' => $raised->filter(fn (array $finding): bool => $this->dismissed($finding))->count(),
                    'last_result' => $last?->result,
                    'last_review' => $last?->uuid,
                    'models' => $own->pluck('model')->filter()->unique()->values()->all(),
                ];
            })
            ->filter(fn (array $row): bool => $row['reviews'] >= $minimum)
            ->sortByDesc(fn (array $row): array => [$row['reviews'], $row['cost']])
            ->values();

        return [
            'period' => $this->period($filters),
            'matching' => $rows->count(),
            'pull_requests' => $rows->take($limit)->map(fn (array $row): array => array_filter($row, fn (mixed $value): bool => $value !== null))->all(),
        ];
    }

    /**
     * The ratings people gave reviews, lowest first, with what the review was.
     *
     * @param  array<string, mixed>  $filters  see self::runs(), and `max_score`
     * @return array<string, mixed>
     */
    public function ratings(array $filters, int $limit): array
    {
        $ratings = ReviewRating::query()
            ->whereIn('review_run_id', $this->runsQuery($filters)->select('id'))
            ->when(isset($filters['max_score']), fn (Builder $query) => $query->where('score', '<=', (int) $filters['max_score']))
            ->orderBy('score')
            ->latest()
            ->latest('id')
            ->get();
        $shown = $ratings->take($limit);
        $runs = ReviewRun::query()
            ->whereIn('id', $shown->pluck('review_run_id')->unique())
            ->get(['id', 'uuid', 'repository_id', 'workspace', 'slug', 'pull_request_id', 'agent', 'model', 'effort', 'result'])
            ->keyBy('id');

        return [
            'period' => $this->period($filters),
            'matching' => $ratings->count(),
            'average' => $ratings->isEmpty() ? null : round((float) $ratings->avg('score'), 2),
            'by_score' => $ratings->countBy('score')->sortKeys()->all(),
            // A run removed in between, with its tenant, takes its rating with it.
            'ratings' => $shown->filter(fn (ReviewRating $rating): bool => $runs->has($rating->review_run_id))->map(function (ReviewRating $rating) use ($runs): array {
                $run = $runs[$rating->review_run_id];
                $fair = collect($rating->findings ?? []);

                return array_filter([
                    'score' => $rating->score,
                    'comment' => $rating->comment === null ? null : Str::limit($rating->comment, 1000),
                    'findings_fair' => $fair->filter()->count(),
                    'findings_unfair' => $fair->reject(fn (mixed $value): bool => (bool) $value)->keys()->values()->all(),
                    'at' => $rating->created_at->toIso8601String(),
                    'review' => $run->uuid,
                    'repository' => $this->repositoryName($run),
                    'pull_request_id' => $run->pull_request_id,
                    'agent' => $run->agent,
                    'model' => $run->model,
                    'effort' => $run->effort,
                    'result' => $run->result,
                ], fn (mixed $value): bool => $value !== null);
            })->values()->all(),
        ];
    }

    /**
     * What the figures mean, so they are read the same way every time.
     *
     * @return array<string, string>
     */
    public static function definitions(): array
    {
        return [
            'reviews.attempts' => 'Runs that started a review: skipped, restarted, stopped, queued and waiting ones are left out.',
            'reviews.reported' => 'Attempts that produced a review.',
            'reviews.failed' => 'Attempts that failed or timed out; failed_cost is what they cost anyway.',
            'cost' => 'Dollars: the reviewer\'s cost plus the sandbox\'s, of every attempt. An attempt whose tokens are known but whose model had no price yet counts as 0 and is counted in unpriced_attempts: with any, partial is true and the totals and ratios are too low. median_review is over priced reviews only.',
            'tokens.cache_hit_rate' => 'Input tokens read from the cache over all input tokens of the group\'s reviews: weighted by tokens, not an average of reviews.',
            'findings.raised' => 'Findings the group\'s reviews reported first: a follow-up review that carries a finding did not raise it. A review that numbers its findings from scratch, a trial and a security review of its own raise all of theirs.',
            'outcomes' => 'How each raised finding ended: the last status reported for it, also after the period, including a verdict settled on the review itself. fixed = changed in the code; acknowledged = left as it is after a person said so; false_positive = a person called it wrong; open = still asked for; outdated = the code moved; unreported = the reviewer stopped reporting it on unchanged code.',
            'opinions' => 'Each person\'s latest verdict (valid, not_a_problem, wrong) and latest fair/unfair on a rating of each raised finding, on any review that reported it; one finding can have several people\'s.',
            'precision' => 'Accepted opinions (valid, fair) over all opinions. Only over judged findings, so it is biased toward findings people bothered to judge.',
            'fix_rate' => 'Raised findings that ended fixed, over all raised.',
            'dismissal_rate' => 'Raised findings that ended acknowledged or false_positive, or whose latest verdict by someone is not_a_problem or wrong, over all raised.',
            'reasons' => 'Why findings were dismissed, as people gave it: nitpick, out_of_scope, intended, handled_elsewhere, misread, duplicate, other.',
            'cost_per_fixed' => 'Cost of the group over its findings that ended fixed.',
            'repository' => 'workspace/slug#id: two repositories with the same name on different hosts or connections are apart.',
        ];
    }

    /**
     * The attempts of a period with the filters, without their findings.
     *
     * Filters: `since`, `until` (CarbonInterface), `tenant` (slug), `repository`
     * (workspace/slug, workspace/slug#id or the id), `agent`, `model`, `effort`,
     * `provider`, `include_custom`.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, ReviewRun>
     */
    public function runs(array $filters): Collection
    {
        return $this->runsQuery($filters)
            ->select(['id', 'uuid', 'tenant_id', 'repository_id', 'workspace', 'slug', 'pull_request_id', 'commit', 'status', 'result', 'cost', 'sandbox_cost', 'input_tokens', 'output_tokens', 'usage', 'model', 'agent', 'provider', 'effort', 'instructions_version', 'custom', 'kind', 'duration_seconds', 'started_at', 'finished_at'])
            ->orderBy('started_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters  see self::runs()
     * @return Builder<ReviewRun>
     */
    protected function runsQuery(array $filters): Builder
    {
        ['since' => $since, 'until' => $until] = $this->bounds($filters);

        $query = ReviewRun::query()
            ->whereNotIn('status', self::NOT_STARTED)
            ->where('started_at', '>=', $since)
            ->where('started_at', '<', $until)
            ->when(! ($filters['include_custom'] ?? false), fn (Builder $query) => $query->where('custom', false))
            ->when(filled($filters['tenant'] ?? null), function (Builder $query) use ($filters): void {
                $tenant = Tenant::query()->where('slug', $filters['tenant'])->first() ?? throw new InvalidArgumentException("There is no tenant {$filters['tenant']}.");
                $query->where('tenant_id', $tenant->getKey());
            })
            ->when(filled($filters['repository'] ?? null), fn (Builder $query) => $query->whereIn('repository_id', $this->repositoryIds((string) $filters['repository'])));

        foreach (['agent', 'model', 'effort', 'provider'] as $field) {
            $query->when(filled($filters[$field] ?? null), fn (Builder $query) => $query->where($field, $filters[$field]));
        }

        return $query;
    }

    /**
     * The repositories a name stands for, removed ones too: their history stays.
     *
     * @return Collection<int, int>
     */
    protected function repositoryIds(string $name): Collection
    {
        $name = strtolower(trim($name));

        if (preg_match('/^(?:(?<name>[^#]+)#)?(?<id>\d+)$/', $name, $match) === 1) {
            $ids = Repository::withTrashed()->whereKey((int) $match['id'])->pluck('id');
        } else {
            [$workspace, $slug] = array_pad(explode('/', $name, 2), 2, '');
            $ids = Repository::withTrashed()->whereRaw('lower(workspace) = ?', [$workspace])->whereRaw('lower(slug) = ?', [$slug])->pluck('id');
        }

        if ($ids->isEmpty()) {
            throw new InvalidArgumentException("There is no repository {$name}: give it as workspace/slug, or as workspace/slug#id when two share the name.");
        }

        return $ids;
    }

    /**
     * Each finding the runs raised, with how it ended and what was said of it.
     *
     * The histories of the runs' pull requests are read a batch of pull requests
     * at a time, and only what a finding needs is kept.
     *
     * @param  Collection<int, ReviewRun>  $runs
     * @return array<string, array<string, mixed>> by series and finding id
     */
    protected function findings(Collection $runs): array
    {
        $reported = $runs->filter(fn (ReviewRun $run): bool => in_array($run->status, PullRequestFeedback::REPORTED, true))->keyBy('id');
        $raised = [];
        // The series each run's findings belong to, for the verdicts on that run.
        $series = [];

        $pullRequests = $reported
            ->filter(fn (ReviewRun $run): bool => ! $run->custom && $run->pull_request_id !== null)
            ->map(fn (ReviewRun $run): array => [$run->repository_id, $run->pull_request_id])
            ->unique(fn (array $pair): string => implode(':', $pair))
            ->values();

        $local = $this->keptHere($pullRequests->pluck(0)->unique()->values()->all());

        foreach ($pullRequests->chunk(self::BATCH) as $batch) {
            $this->readHistories($batch->values()->all(), $reported, $raised, $series, $local);
        }

        // A trial or a security review of its own: its findings are its own.
        $custom = $reported->filter(fn (ReviewRun $run): bool => (bool) $run->custom);

        foreach ($custom->keys()->chunk(self::BATCH) as $ids) {
            foreach (ReviewRun::query()->whereKey($ids->all())->toBase()->get(['id', 'findings']) as $row) {
                $run = $reported[$row->id];
                $prefix = "run-{$run->id}";
                $series[$run->id] = $prefix;

                foreach ($this->decode($row->findings) as $finding) {
                    $key = $prefix.':'.$finding['id'];
                    $raised[$key] ??= $this->record($finding, $run, "{$run->repository_id}:{$run->pull_request_id}", $prefix);
                }
            }
        }

        $this->opinions($series, $raised);

        return $raised;
    }

    /**
     * Walks the reviews of some pull requests in order, to tell which review raised
     * each finding and how it ended.
     *
     * @param  array<int, array{0: int, 1: int}>  $pullRequests  repository and number
     * @param  Collection<int, ReviewRun>  $reported  the period's reported runs, by id
     * @param  array<string, array<string, mixed>>  $raised
     * @param  array<int, string>  $series
     * @param  array<int, true>  $local  repositories whose connection keeps its reviews here
     */
    protected function readHistories(array $pullRequests, Collection $reported, array &$raised, array &$series, array $local): void
    {
        $query = ReviewRun::query()
            ->whereIn('status', PullRequestFeedback::REPORTED)
            ->where('custom', false)
            ->where(function (Builder $query) use ($pullRequests): void {
                $numbers = [];

                foreach ($pullRequests as [$repository, $number]) {
                    $numbers[$repository][] = $number;
                }

                foreach ($numbers as $repository => $own) {
                    $query->orWhere(fn (Builder $pair) => $pair->where('repository_id', $repository)->whereIn('pull_request_id', $own));
                }
            })
            ->orderBy('repository_id')
            ->orderBy('pull_request_id')
            ->orderBy('started_at')
            ->orderBy('id')
            ->toBase()
            // Only what attribution needs: a run's context and output stay in the database.
            ->select(['id', 'repository_id', 'pull_request_id', 'findings']);

        $current = null;
        $prefix = '';
        $seen = [];

        foreach ($query->cursor() as $row) {
            $pullRequest = "{$row->repository_id}:{$row->pull_request_id}";
            $findings = $this->decode($row->findings);

            if ($pullRequest !== $current) {
                [$current, $prefix, $seen] = [$pullRequest, $pullRequest, []];
            }

            // A review numbered from scratch is a series of its own: every review of a
            // connection that keeps its reviews here (it has nothing to follow up on),
            // and one that reports an id of its series as new again and carries nothing.
            $statuses = array_column($findings, 'status');
            $reused = array_filter($findings, fn (array $finding): bool => $finding['status'] === 'new' && isset($seen[$finding['id']]));

            if (isset($local[(int) $row->repository_id]) || ($reused !== [] && array_intersect($statuses, self::CARRIED) === [])) {
                [$prefix, $seen] = ["{$pullRequest}:s{$row->id}", []];
            }

            $series[(int) $row->id] = $prefix;
            $run = $reported->get((int) $row->id);

            foreach ($findings as $finding) {
                $key = $prefix.':'.$finding['id'];

                if (! isset($seen[$finding['id']])) {
                    $seen[$finding['id']] = true;

                    // Raised here: counted when this review is one of the period's.
                    if ($run !== null) {
                        $raised[$key] = $this->record($finding, $run, $pullRequest, $prefix);
                    }
                } elseif (isset($raised[$key])) {
                    $raised[$key]['outcome'] = $this->outcome($finding['status']);
                }
            }
        }
    }

    /**
     * The repositories whose connection keeps its reviews here, as the review's
     * follow-ups decide it: their reviews follow up on nothing.
     *
     * @param  array<int, int>  $repositories
     * @return array<int, true>
     */
    protected function keptHere(array $repositories): array
    {
        $local = [];

        foreach (array_chunk($repositories, 200) as $ids) {
            foreach (Repository::withTrashed()->with('integration')->whereKey($ids)->get() as $repository) {
                if (! rescue(fn (): bool => $repository->sourceControl()->publishes(), true, false)) {
                    $local[$repository->id] = true;
                }
            }
        }

        return $local;
    }

    /**
     * The findings in a run's JSON that have an id, with a lowercase status.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function decode(mixed $json): array
    {
        $findings = is_string($json) ? json_decode($json, true) : $json;

        return collect(is_array($findings) ? $findings : [])
            ->filter(fn (mixed $finding): bool => is_array($finding) && filled($finding['id'] ?? null))
            ->map(fn (array $finding): array => ['id' => (string) $finding['id'], 'status' => strtolower((string) ($finding['status'] ?? 'new'))] + $finding)
            ->values()
            ->all();
    }

    /**
     * What is kept of a finding.
     *
     * @param  array<string, mixed>  $finding
     * @return array<string, mixed>
     */
    protected function record(array $finding, ReviewRun $run, string $pullRequest, string $series): array
    {
        return [
            'pull_request' => $pullRequest,
            'series' => $series,
            'run' => $run,
            'id' => $finding['id'],
            'title' => Str::limit(trim((string) ($finding['title'] ?? '')), 200),
            'category' => strtolower(trim((string) ($finding['category'] ?? ''))) ?: 'correctness',
            'severity' => strtoupper(trim((string) ($finding['severity'] ?? ''))) ?: 'UNKNOWN',
            'confidence' => isset($finding['confidence']) && is_numeric($finding['confidence']) ? (string) $finding['confidence'] : 'none',
            'path' => filled($finding['path'] ?? null) ? $finding['path'].(is_numeric($finding['line'] ?? null) ? ':'.$finding['line'] : '') : null,
            'details' => filled($finding['details'] ?? null) ? Str::limit((string) $finding['details'], 600) : null,
            'follows_up' => filled($finding['follows_up'] ?? null) ? (string) $finding['follows_up'] : null,
            // As the raising review reports it now, which a verdict settled on it changes.
            'outcome' => $this->outcome($finding['status']),
            'verdicts' => [],
            'fair' => 0,
            'unfair' => 0,
        ];
    }

    protected function outcome(string $status): string
    {
        return in_array($status, ReviewPublisher::OPEN, true) ? 'open' : $status;
    }

    /**
     * Adds what people said of each finding, on any review of its series: each
     * person's latest word, since a finding carried to the next review is judged
     * again there.
     *
     * @param  array<int, string>  $series  each run's series, by run id
     * @param  array<string, array<string, mixed>>  $raised
     */
    protected function opinions(array $series, array &$raised): void
    {
        $verdicts = [];
        $ratings = [];

        foreach (array_chunk(array_keys($series), 500) as $ids) {
            foreach (FindingVerdict::query()->whereIn('review_run_id', $ids)->get(['id', 'review_run_id', 'user_id', 'finding_id', 'verdict', 'reason', 'note', 'updated_at']) as $verdict) {
                $key = $series[$verdict->review_run_id].':'.$verdict->finding_id;

                if (isset($raised[$key])) {
                    $verdicts[$key][$verdict->user_id][] = [[$verdict->updated_at?->getTimestamp() ?? 0, $verdict->id], $verdict];
                }
            }

            // A rating's finding votes by when it was given: changing the score later does not renew them.
            foreach (ReviewRating::query()->whereIn('review_run_id', $ids)->get(['id', 'review_run_id', 'user_id', 'findings', 'created_at']) as $rating) {
                foreach ($rating->findings ?? [] as $id => $fair) {
                    $key = $series[$rating->review_run_id].':'.$id;

                    if (isset($raised[$key])) {
                        // Someone who rated without signing in is one rater per rating.
                        $ratings[$key][$rating->user_id ?? 'rating-'.$rating->id][] = [[$rating->created_at->getTimestamp(), $rating->id], (bool) $fair];
                    }
                }
            }
        }

        foreach ($verdicts as $key => $people) {
            foreach ($people as $said) {
                $verdict = $this->latest($said);
                $raised[$key]['verdicts'][] = array_filter([
                    'verdict' => $verdict->verdict->value,
                    'reason' => $verdict->reason?->value,
                    'note' => $verdict->note === null ? null : Str::limit($verdict->note, 300),
                ], fn (mixed $value): bool => $value !== null);
            }
        }

        foreach ($ratings as $key => $people) {
            foreach ($people as $said) {
                $raised[$key][$this->latest($said) ? 'fair' : 'unfair']++;
            }
        }
    }

    /**
     * @template T
     *
     * @param  array<int, array{0: array<int, int>, 1: T}>  $said  what one person said, with when
     * @return T
     */
    protected function latest(array $said): mixed
    {
        usort($said, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        // Never empty: each person said something.
        $last = array_pop($said) ?? throw new InvalidArgumentException('Nothing was said.');

        return $last[1];
    }

    /**
     * Whether a finding passes judged-findings' filters; a verdict and a reason
     * have to be one person's opinion.
     *
     * @param  array<string, mixed>  $finding
     * @param  array<string, mixed>  $filters
     */
    protected function matches(array $finding, array $filters): bool
    {
        $verdict = $filters['verdict'] ?? null;
        $reason = $filters['reason'] ?? null;
        $dismissing = [FindingVerdictKind::NotAProblem->value, FindingVerdictKind::Wrong->value];
        $fits = fn (array $opinion): bool => match ($verdict) {
            null, 'judged' => true,
            'dismissed' => in_array($opinion['verdict'], $dismissing, true),
            default => $opinion['verdict'] === $verdict,
        };

        /** @var array<int, array<string, string>> $verdicts */
        $verdicts = $finding['verdicts'];
        $opinions = collect($verdicts);
        $judged = $reason !== null
            ? $opinions->contains(fn (array $opinion): bool => $fits($opinion) && ($opinion['reason'] ?? null) === $reason)
            : match ($verdict) {
                null => true,
                'judged' => $finding['verdicts'] !== [] || $finding['fair'] + $finding['unfair'] > 0,
                'dismissed' => $opinions->contains($fits) || $finding['unfair'] > 0,
                default => $opinions->contains($fits),
            };

        return $judged
            && (($filters['outcome'] ?? null) === null || $finding['outcome'] === $filters['outcome'])
            && (($filters['category'] ?? null) === null || $finding['category'] === strtolower((string) $filters['category']))
            && (($filters['severity'] ?? null) === null || $finding['severity'] === strtoupper((string) $filters['severity']));
    }

    /**
     * @return array<string, mixed>
     */
    protected function emptyGroup(): array
    {
        return [
            'attempts' => 0, 'reported' => 0, 'failed' => 0, 'unpriced' => 0, 'cost' => 0.0, 'failed_cost' => 0.0, 'costs' => [],
            'input_tokens' => 0, 'output_tokens' => 0, 'cache_read' => 0, 'cache_missed' => 0, 'durations' => [],
            'raised' => 0, 'outcomes' => [], 'opinions' => ['valid' => 0, 'not_a_problem' => 0, 'wrong' => 0, 'fair' => 0, 'unfair' => 0],
            'reasons' => [], 'severities' => [], 'dismissed' => 0, 'judged' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     */
    protected function addRun(array &$group, ReviewRun $run): void
    {
        $cost = $this->cost($run);
        $unpriced = $this->unpriced($run);

        $group['attempts']++;
        $group['cost'] += $cost;
        $group['unpriced'] += $unpriced ? 1 : 0;
        $group['input_tokens'] += (int) $run->input_tokens;
        $group['output_tokens'] += (int) $run->output_tokens;

        if (in_array($run->status, PullRequestFeedback::REPORTED, true)) {
            $group['reported']++;

            if (! $unpriced) {
                $group['costs'][] = $cost;
            }

            if ($run->duration_seconds !== null) {
                $group['durations'][] = $run->duration_seconds;
            }

            foreach ($run->usage ?? [] as $types) {
                $group['cache_read'] += (int) ($types['cache_read'] ?? 0);
                $group['cache_missed'] += (int) ($types['input'] ?? 0) + (int) ($types['cache_creation'] ?? 0);
            }
        } elseif (in_array($run->status, self::FAILED, true)) {
            $group['failed']++;
            $group['failed_cost'] += $cost;
        }
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>  $finding
     */
    protected function addFinding(array &$group, array $finding): void
    {
        $group['raised']++;
        $group['outcomes'][$finding['outcome']] = ($group['outcomes'][$finding['outcome']] ?? 0) + 1;
        $group['severities'][$finding['severity']] = ($group['severities'][$finding['severity']] ?? 0) + 1;

        foreach ($finding['verdicts'] as $verdict) {
            $group['opinions'][$verdict['verdict']]++;

            if (isset($verdict['reason'])) {
                $group['reasons'][$verdict['reason']] = ($group['reasons'][$verdict['reason']] ?? 0) + 1;
            }
        }

        $group['opinions']['fair'] += $finding['fair'];
        $group['opinions']['unfair'] += $finding['unfair'];
        $group['judged'] += $finding['verdicts'] !== [] || $finding['fair'] + $finding['unfair'] > 0 ? 1 : 0;
        $group['dismissed'] += $this->dismissed($finding) ? 1 : 0;
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    protected function dismissed(array $finding): bool
    {
        return in_array($finding['outcome'], ['acknowledged', 'false_positive'], true)
            || array_intersect(array_column($finding['verdicts'], 'verdict'), [FindingVerdictKind::NotAProblem->value, FindingVerdictKind::Wrong->value]) !== [];
    }

    /**
     * @param  array<string, mixed>  $all
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    protected function merge(array $all, array $group): array
    {
        foreach ($group as $field => $value) {
            if (is_array($value) && array_is_list($value)) {
                $all[$field] = [...$all[$field], ...$value];
            } elseif (is_array($value)) {
                foreach ($value as $key => $count) {
                    $all[$field][$key] = ($all[$field][$key] ?? 0) + $count;
                }
            } else {
                $all[$field] += $value;
            }
        }

        return $all;
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    protected function summarise(array $group, bool $withCost): array
    {
        $opinions = $group['opinions'];
        $accepted = $opinions['valid'] + $opinions['fair'];
        $all = $accepted + $opinions['not_a_problem'] + $opinions['wrong'] + $opinions['unfair'];
        $fixed = (int) ($group['outcomes']['fixed'] ?? 0);
        $raised = $group['raised'];
        arsort($group['reasons']);
        ksort($group['outcomes']);

        $findings = [
            'raised' => $raised,
            'outcomes' => $group['outcomes'],
            'severities' => $group['severities'],
            'judged' => $group['judged'],
            'opinions' => $opinions,
            'precision' => $all === 0 ? null : round($accepted / $all, 3),
            'fix_rate' => $raised === 0 ? null : round($fixed / $raised, 3),
            'dismissal_rate' => $raised === 0 ? null : round($group['dismissed'] / $raised, 3),
            'reasons' => $group['reasons'],
        ];

        if (! $withCost) {
            return ['findings' => $findings];
        }

        $cache = $group['cache_read'] + $group['cache_missed'];

        return [
            'reviews' => [
                'attempts' => $group['attempts'],
                'reported' => $group['reported'],
                'failed' => $group['failed'],
            ],
            'cost' => array_filter([
                'total' => round($group['cost'], 2),
                'failed_cost' => round($group['failed_cost'], 2),
                'per_review' => $group['reported'] === 0 ? null : round($group['cost'] / $group['reported'], 3),
                'median_review' => $this->median($group['costs'], 3),
                'per_finding' => $raised === 0 ? null : round($group['cost'] / $raised, 3),
                'per_fixed' => $fixed === 0 ? null : round($group['cost'] / $fixed, 3),
                'unpriced_attempts' => $group['unpriced'],
                'partial' => $group['unpriced'] > 0,
            ], fn (mixed $value): bool => $value !== null),
            'tokens' => [
                'input' => $group['input_tokens'],
                'output' => $group['output_tokens'],
                'cache_hit_rate' => $cache === 0 ? null : round($group['cache_read'] / $cache, 3),
            ],
            'median_minutes' => ($median = $this->median($group['durations'], 0)) === null ? null : round($median / 60, 1),
            'findings' => $findings + ['per_review' => $group['reported'] === 0 ? null : round($raised / $group['reported'], 2)],
        ];
    }

    /**
     * @param  array<string, string>  $complexity
     * @param  array<int, string>  $tenants  slugs by id
     */
    protected function runGroup(ReviewRun $run, string $groupBy, array $complexity, array $tenants): string
    {
        return (string) match ($groupBy) {
            'variant' => implode(' · ', array_filter([$run->agent, $run->model, $run->effort])) ?: 'unknown',
            'tenant' => $tenants[$run->tenant_id] ?? $run->tenant_id,
            'repository' => $this->repositoryName($run),
            'complexity' => $complexity["{$run->repository_id}:{$run->commit}"] ?? 'unclassified',
            'day' => $run->started_at->format('Y-m-d'),
            'week' => $run->started_at->format('o-\WW'),
            'month' => $run->started_at->format('Y-m'),
            default => $run->{$groupBy} ?? 'none',
        };
    }

    protected function repositoryName(ReviewRun $run): string
    {
        return "{$run->workspace}/{$run->slug}#{$run->repository_id}";
    }

    /**
     * The complexity each reviewed commit was classified as: a classification is
     * reused for the same commit in another pull request.
     *
     * @param  Collection<int, ReviewRun>  $runs
     * @return array<string, string> by "repository:commit"
     */
    protected function complexities(Collection $runs): array
    {
        $found = [];

        foreach ($runs->whereNotNull('commit')->groupBy('repository_id') as $repository => $own) {
            foreach ($own->pluck('commit')->unique()->chunk(200) as $commits) {
                $classifications = ReviewClassification::query()
                    ->where('repository_id', $repository)
                    ->whereIn('commit', $commits->values()->all())
                    ->get(['repository_id', 'commit', 'complexity']);

                foreach ($classifications as $classification) {
                    $found["{$classification->repository_id}:{$classification->commit}"] = $classification->complexity->value;
                }
            }
        }

        return $found;
    }

    /**
     * @param  Collection<int, ReviewRun>  $runs
     * @return array<string, string> by "repository:pull request"
     */
    protected function titles(Collection $runs): array
    {
        $titles = [];

        foreach ($runs->groupBy('repository_id') as $repository => $own) {
            foreach ($own->pluck('pull_request_id')->unique()->chunk(500) as $numbers) {
                OpenPullRequest::query()
                    ->where('repository_id', $repository)
                    ->whereIn('pull_request_id', $numbers->values()->all())
                    ->get(['repository_id', 'pull_request_id', 'title'])
                    ->each(function (OpenPullRequest $record) use (&$titles): void {
                        $titles["{$record->repository_id}:{$record->pull_request_id}"] = (string) $record->title;
                    });
            }
        }

        return $titles;
    }

    /**
     * The most findings in a row that each follow up on the one before, counting
     * only findings raised in the period.
     *
     * @param  Collection<int, array<string, mixed>>  $findings  of one pull request
     */
    protected function longestChain(Collection $findings): int
    {
        $parents = $findings->mapWithKeys(fn (array $finding): array => [
            $finding['series'].':'.$finding['id'] => $finding['follows_up'] === null ? null : $finding['series'].':'.$finding['follows_up'],
        ])->all();
        $longest = 0;

        foreach (array_keys($parents) as $id) {
            $length = 1;
            $seen = [$id => true];

            while (($parent = $parents[$id] ?? null) !== null && array_key_exists($parent, $parents) && ! isset($seen[$parent])) {
                $seen[$parent] = true;
                $id = $parent;
                $length++;
            }

            $longest = max($longest, $length);
        }

        return $longest;
    }

    protected function cost(ReviewRun $run): float
    {
        return (float) $run->cost + (float) $run->sandbox_cost;
    }

    /**
     * Tokens recorded, but no price for its model yet: its cost is not known.
     */
    protected function unpriced(ReviewRun $run): bool
    {
        return $run->cost === null && $run->usage !== null;
    }

    /**
     * @param  array<int, float|int>  $values
     */
    protected function median(array $values, int $precision): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return round(count($values) % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2, $precision);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{since: CarbonInterface, until: CarbonInterface}
     */
    protected function bounds(array $filters): array
    {
        $until = $filters['until'] ?? now();
        $since = $filters['since'] ?? $until->copy()->subDays(30);

        if ($since->greaterThanOrEqualTo($until)) {
            throw new InvalidArgumentException('`since` has to be before `until`.');
        }

        if ($since->diffInDays($until) > self::MAX_DAYS) {
            throw new InvalidArgumentException('Ask for at most '.self::MAX_DAYS.' days at a time.');
        }

        return ['since' => $since, 'until' => $until];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{since: string, until: string}
     */
    protected function period(array $filters): array
    {
        ['since' => $since, 'until' => $until] = $this->bounds($filters);

        return ['since' => $since->toIso8601String(), 'until' => $until->toIso8601String()];
    }
}
