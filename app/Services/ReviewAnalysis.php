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
 * A finding is one per pull request: its id on that pull request. It belongs to
 * the review that raised it (where it was first `new`), so a model is judged on
 * what it found rather than on what it carried forward. How it ended is the last
 * status any review of the pull request reported for it, also after the period.
 * The teams' word on it is every verdict on the review's page or through an
 * assistant, and every fair or unfair on a rating.
 */
class ReviewAnalysis
{
    /** What a summary can be grouped by: a property of the review. */
    public const RUN_GROUPS = ['variant', 'agent', 'model', 'effort', 'provider', 'tenant', 'repository', 'instructions_version', 'complexity', 'day', 'week', 'month'];

    /** What a summary can be grouped by: a property of the finding, which has no cost of its own. */
    public const FINDING_GROUPS = ['category', 'severity', 'confidence'];

    /** Runs that ended without a review, whose cost bought nothing. */
    public const FAILED = [ReviewRun::STATUS_FAILED, ReviewRun::STATUS_TIMEOUT];

    /** The longest period one question reads. */
    public const MAX_DAYS = 366;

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
        $findings = $this->findings($runs);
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

        foreach ($findings as $finding) {
            $run = $finding['run'];
            $key = $byFinding
                ? (string) ($finding[$groupBy] ?? 'none')
                : $this->runGroup($run, $groupBy, $complexity, $tenants);

            // A finding raised by a run outside the filters is not counted: only the
            // runs read here raise findings, so this is for safety only.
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
        $findings = $this->findings($this->runs($filters));

        $matching = collect($findings)
            ->filter(function (array $finding) use ($filters): bool {
                $verdict = $filters['verdict'] ?? null;
                $kinds = array_column($finding['verdicts'], 'verdict');

                return match ($verdict) {
                    null => true,
                    'dismissed' => array_intersect($kinds, [FindingVerdictKind::NotAProblem->value, FindingVerdictKind::Wrong->value]) !== [] || $finding['unfair'] > 0,
                    'judged' => $kinds !== [] || $finding['fair'] + $finding['unfair'] > 0,
                    default => in_array($verdict, $kinds, true),
                }
                && (($filters['reason'] ?? null) === null || in_array($filters['reason'], array_column($finding['verdicts'], 'reason'), true))
                && (($filters['outcome'] ?? null) === null || $finding['outcome'] === $filters['outcome'])
                && (($filters['category'] ?? null) === null || $finding['category'] === strtolower((string) $filters['category']))
                && (($filters['severity'] ?? null) === null || $finding['severity'] === strtoupper((string) $filters['severity']));
            })
            ->sortByDesc(fn (array $finding): int => $finding['run']->started_at->getTimestamp());

        return [
            'period' => $this->period($filters),
            'matching' => $matching->count(),
            'findings' => $matching->take($limit)->map(fn (array $finding): array => array_filter([
                'repository' => $finding['run']->workspace.'/'.$finding['run']->slug,
                'pull_request_id' => $finding['run']->pull_request_id,
                'id' => $finding['id'],
                'title' => $finding['title'],
                'category' => $finding['category'],
                'severity' => $finding['severity'],
                'confidence' => $finding['confidence'],
                'path' => $finding['path'],
                'details' => $finding['details'] === null ? null : Str::limit($finding['details'], 600),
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
                ],
            ], fn (mixed $value): bool => $value !== null && $value !== []))->values()->all(),
        ];
    }

    /**
     * Pull requests that took many reviews: how many, at what cost, how many
     * findings each round raised and how long the chains of follow-up findings got.
     *
     * @param  array<string, mixed>  $filters  see self::runs()
     * @return array<string, mixed>
     */
    public function rounds(array $filters, int $minimum, int $limit): array
    {
        $runs = $this->runs($filters)->filter(fn (ReviewRun $run): bool => $run->pull_request_id !== null);
        $findings = collect($this->findings($runs))->groupBy(fn (array $finding): string => $finding['pull_request']);
        $titles = $this->titles($runs);

        $rows = $runs
            ->groupBy(fn (ReviewRun $run): string => "{$run->repository_id}:{$run->pull_request_id}")
            ->map(function (Collection $own, string $key) use ($findings, $titles): array {
                $reported = $own->filter(fn (ReviewRun $run): bool => in_array($run->status, PullRequestFeedback::REPORTED, true))->sortBy('started_at');
                $raised = $findings->get($key, collect());
                $last = $reported->last();

                return [
                    'repository' => $own->first()->workspace.'/'.$own->first()->slug,
                    'pull_request_id' => $own->first()->pull_request_id,
                    'title' => $titles[$key] ?? null,
                    'reviews' => $reported->count(),
                    'attempts' => $own->count(),
                    'cost' => round($own->sum(fn (ReviewRun $run): float => $this->cost($run)), 2),
                    'raised_per_review' => $reported->map(fn (ReviewRun $run): int => $raised->filter(fn (array $finding): bool => $finding['run']->is($run))->count())->values()->all(),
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
            'pull_requests' => $rows->take($limit)->all(),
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
            ->get();
        $runs = ReviewRun::query()
            ->whereIn('id', $ratings->take($limit)->pluck('review_run_id')->unique())
            ->get(['id', 'uuid', 'workspace', 'slug', 'pull_request_id', 'agent', 'model', 'effort', 'result'])
            ->keyBy('id');

        return [
            'period' => $this->period($filters),
            'matching' => $ratings->count(),
            'average' => $ratings->isEmpty() ? null : round((float) $ratings->avg('score'), 2),
            'by_score' => $ratings->countBy('score')->sortKeys()->all(),
            'ratings' => $ratings->take($limit)->map(function (ReviewRating $rating) use ($runs): array {
                $run = $runs[$rating->review_run_id];
                $fair = collect($rating->findings ?? []);

                return array_filter([
                    'score' => $rating->score,
                    'comment' => $rating->comment === null ? null : Str::limit($rating->comment, 1000),
                    'findings_fair' => $fair->filter()->count(),
                    'findings_unfair' => $fair->reject(fn (mixed $value): bool => (bool) $value)->keys()->values()->all(),
                    'at' => $rating->created_at->toIso8601String(),
                    'review' => $run->uuid,
                    'repository' => $run->workspace.'/'.$run->slug,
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
            'reviews.attempts' => 'Runs that started a review: skipped, restarted and stopped ones are left out.',
            'reviews.reported' => 'Attempts that produced a review.',
            'reviews.failed' => 'Attempts that failed or timed out; failed_cost is what they cost anyway.',
            'cost' => 'Dollars: the reviewer\'s cost plus the sandbox\'s, of every attempt.',
            'findings.raised' => 'Findings first reported (status new) by the reviews of the group.',
            'outcomes' => 'How each raised finding ended: the last status any review of its pull request reported. fixed = changed in the code; acknowledged = left as it is after a person said so; false_positive = a person called it wrong; open = still asked for; outdated = the code moved; unreported = the reviewer stopped reporting it on unchanged code.',
            'opinions' => 'Each person\'s latest verdict (valid, not_a_problem, wrong) and latest fair/unfair on a rating of each raised finding, on any review of its pull request; one finding can have several people\'s.',
            'precision' => 'Accepted opinions (valid, fair) over all opinions. Only over judged findings, so it is biased toward findings people bothered to judge.',
            'fix_rate' => 'Raised findings that ended fixed, over all raised.',
            'dismissal_rate' => 'Raised findings that ended acknowledged or false_positive, or that someone judged not_a_problem or wrong, over all raised.',
            'reasons' => 'Why findings were dismissed, as people gave it: nitpick, out_of_scope, intended, handled_elsewhere, misread, duplicate, other.',
            'cost_per_fixed' => 'Cost of the group over its findings that ended fixed.',
        ];
    }

    /**
     * The runs of a period with the filters, findings included.
     *
     * Filters: `since`, `until` (CarbonInterface), `tenant` (slug), `repository`
     * (workspace/slug), `agent`, `model`, `effort`, `provider`, `include_custom`.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, ReviewRun>
     */
    public function runs(array $filters): Collection
    {
        return $this->runsQuery($filters)
            ->select(['id', 'uuid', 'tenant_id', 'repository_id', 'workspace', 'slug', 'pull_request_id', 'commit', 'status', 'result', 'findings', 'cost', 'sandbox_cost', 'input_tokens', 'output_tokens', 'usage', 'model', 'agent', 'provider', 'effort', 'instructions_version', 'custom', 'kind', 'duration_seconds', 'started_at', 'finished_at'])
            ->orderBy('started_at')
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
            ->whereNotIn('status', PullRequestFeedback::NO_ATTEMPT)
            ->where('started_at', '>=', $since)
            ->where('started_at', '<', $until)
            ->when(! ($filters['include_custom'] ?? false), fn (Builder $query) => $query->where('custom', false))
            ->when(filled($filters['tenant'] ?? null), function (Builder $query) use ($filters): void {
                $tenant = Tenant::query()->where('slug', $filters['tenant'])->first() ?? throw new InvalidArgumentException("There is no tenant {$filters['tenant']}.");
                $query->where('tenant_id', $tenant->getKey());
            })
            ->when(filled($filters['repository'] ?? null), function (Builder $query) use ($filters): void {
                [$workspace, $slug] = array_pad(explode('/', strtolower(trim((string) $filters['repository'])), 2), 2, '');
                $ids = Repository::query()->whereRaw('lower(workspace) = ?', [$workspace])->whereRaw('lower(slug) = ?', [$slug])->pluck('id');

                if ($ids->isEmpty()) {
                    throw new InvalidArgumentException("There is no repository {$filters['repository']}: give it as workspace/slug.");
                }

                $query->whereIn('repository_id', $ids);
            });

        foreach (['agent', 'model', 'effort', 'provider'] as $field) {
            $query->when(filled($filters[$field] ?? null), fn (Builder $query) => $query->where($field, $filters[$field]));
        }

        return $query;
    }

    /**
     * Each finding the runs raised, with how it ended and what was said of it.
     *
     * How it ended is read from every review of its pull request, after the period
     * too: a finding raised last week may have been fixed yesterday.
     *
     * @param  Collection<int, ReviewRun>  $runs
     * @return array<string, array<string, mixed>> by "repository:pull request:finding"
     */
    protected function findings(Collection $runs): array
    {
        $runs = $runs->filter(fn (ReviewRun $run): bool => $run->pull_request_id !== null && in_array($run->status, PullRequestFeedback::REPORTED, true));

        if ($runs->isEmpty()) {
            return [];
        }

        $raised = [];

        foreach ($runs as $run) {
            foreach ($run->findings ?? [] as $finding) {
                if (blank($finding['id'] ?? null) || strtolower((string) ($finding['status'] ?? 'new')) !== 'new') {
                    continue;
                }

                $key = $this->prefix($run).':'.$finding['id'];

                // The first review to call it new raised it; a later one that does again is carrying it.
                $raised[$key] ??= [
                    'key' => $key,
                    'pull_request' => $this->prefix($run),
                    'run' => $run,
                    'id' => (string) $finding['id'],
                    'title' => Str::limit(trim((string) ($finding['title'] ?? '')), 200),
                    'category' => strtolower(trim((string) ($finding['category'] ?? ''))) ?: 'correctness',
                    'severity' => strtoupper(trim((string) ($finding['severity'] ?? ''))) ?: 'UNKNOWN',
                    'confidence' => isset($finding['confidence']) && is_numeric($finding['confidence']) ? (string) $finding['confidence'] : 'none',
                    'path' => filled($finding['path'] ?? null) ? $finding['path'].(is_numeric($finding['line'] ?? null) ? ':'.$finding['line'] : '') : null,
                    'details' => filled($finding['details'] ?? null) ? (string) $finding['details'] : null,
                    'follows_up' => filled($finding['follows_up'] ?? null) ? (string) $finding['follows_up'] : null,
                    // A trial's stays as it reported it: no later review reports it again.
                    'outcome' => 'open',
                    'verdicts' => [],
                    'fair' => 0,
                    'unfair' => 0,
                ];
            }
        }

        $this->outcomes($runs, $raised);
        $this->opinions($runs, $raised);

        return $raised;
    }

    /**
     * Sets each finding's outcome: the last status a review of its pull request reported.
     *
     * @param  Collection<int, ReviewRun>  $runs
     * @param  array<string, array<string, mixed>>  $raised
     */
    protected function outcomes(Collection $runs, array &$raised): void
    {
        $pullRequests = $runs->groupBy('repository_id')->map(fn (Collection $own): array => $own->pluck('pull_request_id')->unique()->values()->all());

        foreach ($pullRequests as $repository => $numbers) {
            foreach (array_chunk($numbers, 200) as $chunk) {
                ReviewRun::query()
                    ->select(['id', 'repository_id', 'pull_request_id', 'custom', 'findings', 'started_at'])
                    ->where('repository_id', $repository)
                    ->whereIn('pull_request_id', $chunk)
                    ->whereIn('status', PullRequestFeedback::REPORTED)
                    ->where('custom', false)
                    ->orderBy('started_at')
                    ->orderBy('id')
                    ->each(function (ReviewRun $run) use (&$raised): void {
                        foreach ($run->findings ?? [] as $finding) {
                            $key = $this->prefix($run).':'.($finding['id'] ?? '');

                            if (isset($raised[$key])) {
                                $status = strtolower((string) ($finding['status'] ?? 'new'));
                                $raised[$key]['outcome'] = in_array($status, ReviewPublisher::OPEN, true) ? 'open' : $status;
                            }
                        }
                    });
            }
        }
    }

    /**
     * Adds what people said of each finding, on any review of its pull request
     * (a trial's only on the trial): each person's latest word, since a finding
     * carried to the next review is judged again there.
     *
     * @param  Collection<int, ReviewRun>  $runs
     * @param  array<string, array<string, mixed>>  $raised
     */
    protected function opinions(Collection $runs, array &$raised): void
    {
        $pullRequests = $runs->groupBy('repository_id')->map(fn (Collection $own): array => $own->pluck('pull_request_id')->unique()->values()->all());
        $runKeys = [];
        $order = [];

        foreach ($pullRequests as $repository => $numbers) {
            foreach (array_chunk($numbers, 200) as $chunk) {
                $own = ReviewRun::query()
                    ->where('repository_id', $repository)
                    ->whereIn('pull_request_id', $chunk)
                    ->orderBy('started_at')
                    ->orderBy('id')
                    ->get(['id', 'repository_id', 'pull_request_id', 'custom']);

                foreach ($own as $run) {
                    $runKeys[$run->id] = $this->prefix($run);
                    $order[$run->id] = count($order);
                }
            }
        }

        $verdicts = [];
        $ratings = [];

        foreach (array_chunk(array_keys($runKeys), 500) as $ids) {
            foreach (FindingVerdict::query()->whereIn('review_run_id', $ids)->get(['review_run_id', 'user_id', 'finding_id', 'verdict', 'reason', 'note', 'updated_at']) as $verdict) {
                $key = $runKeys[$verdict->review_run_id].':'.$verdict->finding_id;

                if (isset($raised[$key])) {
                    $verdicts[$key][$verdict->user_id][] = [[$order[$verdict->review_run_id], $verdict->updated_at?->getTimestamp() ?? 0], $verdict];
                }
            }

            foreach (ReviewRating::query()->whereIn('review_run_id', $ids)->get(['id', 'review_run_id', 'user_id', 'findings']) as $rating) {
                foreach ($rating->findings ?? [] as $id => $fair) {
                    $key = $runKeys[$rating->review_run_id].':'.$id;

                    if (isset($raised[$key])) {
                        // Someone who rated without signing in is one rater per rating.
                        $ratings[$key][$rating->user_id ?? 'rating-'.$rating->id][] = [[$order[$rating->review_run_id], $rating->id], (bool) $fair];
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
     * What a finding's id is unique within: its pull request, or a trial of its own,
     * which numbers its findings from F1 again.
     */
    protected function prefix(ReviewRun $run): string
    {
        return "{$run->repository_id}:{$run->pull_request_id}".($run->custom ? ":trial-{$run->id}" : '');
    }

    /**
     * @return array<string, mixed>
     */
    protected function emptyGroup(): array
    {
        return [
            'attempts' => 0, 'reported' => 0, 'failed' => 0, 'cost' => 0.0, 'failed_cost' => 0.0, 'costs' => [],
            'input_tokens' => 0, 'output_tokens' => 0, 'cache' => [], 'durations' => [],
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

        $group['attempts']++;
        $group['cost'] += $cost;
        $group['input_tokens'] += (int) $run->input_tokens;
        $group['output_tokens'] += (int) $run->output_tokens;

        if (in_array($run->status, PullRequestFeedback::REPORTED, true)) {
            $group['reported']++;
            $group['costs'][] = $cost;

            if ($run->duration_seconds !== null) {
                $group['durations'][] = $run->duration_seconds;
            }

            if (($rate = $run->cacheHitRate()) !== null) {
                $group['cache'][] = $rate;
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

        return [
            'reviews' => [
                'attempts' => $group['attempts'],
                'reported' => $group['reported'],
                'failed' => $group['failed'],
            ],
            'cost' => [
                'total' => round($group['cost'], 2),
                'failed_cost' => round($group['failed_cost'], 2),
                'per_review' => $group['reported'] === 0 ? null : round($group['cost'] / $group['reported'], 3),
                'median_review' => $this->median($group['costs'], 3),
                'per_finding' => $raised === 0 ? null : round($group['cost'] / $raised, 3),
                'per_fixed' => $fixed === 0 ? null : round($group['cost'] / $fixed, 3),
            ],
            'tokens' => [
                'input' => $group['input_tokens'],
                'output' => $group['output_tokens'],
                'cache_hit_rate' => $group['cache'] === [] ? null : round(array_sum($group['cache']) / count($group['cache']), 3),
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
            'repository' => $run->workspace.'/'.$run->slug,
            'complexity' => $complexity["{$run->repository_id}:{$run->pull_request_id}:{$run->commit}"] ?? 'unclassified',
            'day' => $run->started_at->format('Y-m-d'),
            'week' => $run->started_at->format('o-\WW'),
            'month' => $run->started_at->format('Y-m'),
            default => $run->{$groupBy} ?? 'none',
        };
    }

    /**
     * The complexity each reviewed commit was classified as.
     *
     * @param  Collection<int, ReviewRun>  $runs
     * @return array<string, string> by "repository:pull request:commit"
     */
    protected function complexities(Collection $runs): array
    {
        $found = [];

        foreach ($runs->whereNotNull('pull_request_id')->groupBy('repository_id') as $repository => $own) {
            foreach ($own->pluck('pull_request_id')->unique()->chunk(200) as $chunk) {
                $classifications = ReviewClassification::query()
                    ->where('repository_id', $repository)
                    ->whereIn('pull_request_id', $chunk->values())
                    ->get(['repository_id', 'pull_request_id', 'commit', 'complexity']);

                foreach ($classifications as $classification) {
                    $found["{$classification->repository_id}:{$classification->pull_request_id}:{$classification->commit}"] = $classification->complexity->value;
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
        return OpenPullRequest::query()
            ->whereIn('repository_id', $runs->pluck('repository_id')->unique())
            ->get(['repository_id', 'pull_request_id', 'title'])
            ->mapWithKeys(fn (OpenPullRequest $record): array => ["{$record->repository_id}:{$record->pull_request_id}" => (string) $record->title])
            ->all();
    }

    /**
     * The most findings in a row that each follow up on the one before.
     *
     * @param  Collection<int, array<string, mixed>>  $findings  of one pull request
     */
    protected function longestChain(Collection $findings): int
    {
        $parents = $findings->pluck('follows_up', 'id')->all();
        $longest = 0;

        foreach (array_keys($parents) as $id) {
            $length = 1;
            $seen = [$id => true];

            while (($parent = $parents[$id] ?? null) !== null && ! isset($seen[$parent])) {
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
