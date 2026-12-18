<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PreviousReviewUnknown;
use App\Models\Repository;
use App\Models\ReviewRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * One comment on the pull request for each review: what that review found, next
 * to the description, which always says where the whole pull request stands.
 *
 * The description is rewritten every run, so it keeps no record of what one run
 * did. This comment does: the commit it reviewed and the one before, its result,
 * its own summary, and which findings it raised, saw resolved or saw come back,
 * against the review before it.
 *
 * It carries the reply marker, so it reads as the review's own and never as a
 * person talking or asking, and a marker with the run's id, so a run that is
 * published again — after its findings are settled, or on a retry — does not
 * post it twice.
 */
class ReviewRunComment
{
    /** Names the run a comment is for. */
    public const RUN_MARKER = '/^\[\/\/\]:\s*#\s*\(ai-review-run id=(?<id>[0-9a-zA-Z\-]+)\)/m';

    /**
     * The review's own marker, whole: the commit it reviewed, and after it `at=`,
     * and since these comments `run=` and `previous=` (a run's uuid, or `none`).
     */
    /** The `previous=` of a review published while the one before could not be read. */
    public const UNKNOWN = 'unknown';

    public const MARKER = '/^\[\/\/\]:\s*#\s*\(ai-review reviewed=(?<commit>[0-9a-f]{7,40})(?<rest>[^)\n]*)\)/m';

    /** The most findings listed under each heading; the description lists them all. */
    protected const MAX_LISTED = 10;

    /**
     * Whether the team wants it: on unless it turned it off.
     */
    public static function wanted(Repository $repository): bool
    {
        return ReviewSettings::defaults($repository->tenant)->run_comments !== 'false';
    }

    /**
     * Posts the comment for a run, once.
     *
     * Never throws: the review is on the pull request by now, and this is the
     * record next to it, not the review itself.
     *
     * @param  array<int, array<string, mixed>>  $comments  the pull request's comments as read before publishing
     * @param  ReviewRun|null  $previous  the review readers saw before this one: see self::previousRun()
     * @return string what happened, for the run's log
     */
    public function post(Repository $repository, ReviewRun $run, array $comments, ?ReviewRun $previous = null): string
    {
        try {
            if (! self::wanted($repository)) {
                return 'off';
            }

            if ($this->alreadyPosted($run, $comments)) {
                return 'already posted';
            }

            $repository->sourceControl()->addPullRequestComment((string) $run->pull_request_id, $this->body($repository, $run, $previous));
        } catch (Throwable $exception) {
            report($exception);

            return 'failed: '.$exception->getMessage();
        }

        return 'posted';
    }

    /**
     * The comment, whole.
     */
    public function body(Repository $repository, ReviewRun $run, ?ReviewRun $previous): string
    {
        $sourceControl = $repository->sourceControl();
        $commit = fn (string $sha): string => '[`'.substr($sha, 0, 8).'`]('.$sourceControl->commitUrl($sha).')';

        $lines = [
            '### AI review of '.$commit($run->commit),
            '',
            '**Result:** '.ReviewPublisher::verdictInWords($run)
                .($previous === null ? ' · the first review' : ' · since '.$commit($previous->commit)
                    // As the verdicts read: a manual review cleared is a change the stored results do not show.
                    .(ReviewPublisher::verdictInWords($previous) !== ReviewPublisher::verdictInWords($run) ? ', was '.ReviewPublisher::verdictInWords($previous) : '')),
        ];

        if (trim((string) $run->summary) !== '') {
            $lines[] = '';
            $lines[] = ReviewPublisher::spaced(trim((string) $run->summary));
        }

        $delta = $this->delta($run, $previous);
        $open = count(array_filter($this->findings($run), fn (array $finding): bool => in_array($this->status($finding), ReviewPublisher::OPEN, true)));

        $lines[] = '';
        $lines[] = '**This review:** '.$this->count($delta['new'], 'new').', '
            .$this->count($delta['resolved'], 'resolved')
            .($delta['reopened'] === [] ? '' : ', '.$this->count($delta['reopened'], 'reopened'))
            .'. '.$open.' open in all.';

        foreach (['new' => 'New', 'resolved' => 'Resolved', 'reopened' => 'Reopened'] as $key => $heading) {
            if ($delta[$key] === []) {
                continue;
            }

            $lines[] = '';
            $lines[] = $heading.':';

            foreach (array_slice($delta[$key], 0, self::MAX_LISTED) as $finding) {
                $lines[] = '- '.$this->line($finding);
            }

            if (count($delta[$key]) > self::MAX_LISTED) {
                $lines[] = '- and '.(count($delta[$key]) - self::MAX_LISTED).' more, in the description.';
            }
        }

        $lines[] = '';
        $lines[] = ReviewPublisher::REPLY_MARKER;
        $lines[] = '[//]: # (ai-review-run id='.$run->uuid.')';

        return implode("\n", $lines);
    }

    /**
     * What this run raised, saw resolved and saw come back, against the review
     * before it. With none before, every open finding is new.
     *
     * @return array{new: array<int, array<string, mixed>>, resolved: array<int, array<string, mixed>>, reopened: array<int, array<string, mixed>>}
     */
    public function delta(ReviewRun $run, ?ReviewRun $previous): array
    {
        $before = [];

        foreach ($previous === null ? [] : $this->findings($previous) as $finding) {
            $before[(string) ($finding['id'] ?? '')] = $this->status($finding);
        }

        $delta = ['new' => [], 'resolved' => [], 'reopened' => []];

        foreach ($this->findings($run) as $finding) {
            $now = $this->status($finding);
            $was = $before[(string) ($finding['id'] ?? '')] ?? null;
            $isOpen = in_array($now, ReviewPublisher::OPEN, true);

            if ($isOpen && ($was === null || $now === 'new')) {
                $delta['new'][] = $finding;
                // One the review had stopped reporting is back too, though `unreported` is not resolved.
            } elseif ($isOpen && ($was === 'unreported' || in_array($was, ReviewPublisher::RESOLVED, true))) {
                $delta['reopened'][] = $finding;
            } elseif (in_array($now, ReviewPublisher::RESOLVED, true) && in_array($was, ReviewPublisher::OPEN, true)) {
                $delta['resolved'][] = $finding;
            }
        }

        return $delta;
    }

    /**
     * The review readers saw before this one, read once, before this run rewrites
     * the description: the publisher writes it into this run's marker as
     * `previous=`, so publishing the run again compares with the same review.
     *
     * - The marker names this run itself: it was published before, and says which
     *   review it followed (`none` for the first).
     * - It names another run: that one, which was published.
     * - An older marker without a run: the newest finished review of its commit
     *   that was finished by the time the marker was written.
     * - No marker in the description: the last summary comment's, from before the
     *   review moved into the description.
     *
     * Not merely the last review to finish: an older run that finishes after a
     * newer one published is never shown.
     *
     * @param  array<int, array<string, mixed>>  $comments
     */
    public function previousRun(ReviewRun $run, string $description, array $comments = []): ?ReviewRun
    {
        $marker = $this->lastMarker($description) ?? $this->lastMarker($this->summaryComment($comments));

        if ($run->pull_request_id === null || $marker === null) {
            return null;
        }

        $runs = ReviewRun::query()
            ->where('repository_id', $run->repository_id)
            ->where('pull_request_id', $run->pull_request_id)
            // A trial or a security review of its own is not the pull request's review.
            ->where('custom', false)
            ->whereKeyNot($run->getKey());

        if ($marker['run'] === $run->uuid && $marker['previous'] === self::UNKNOWN) {
            throw new PreviousReviewUnknown('The review before this one was not known when it was published.');
        }

        if ($marker['run'] === $run->uuid && $marker['previous'] !== null) {
            return $marker['previous'] === 'none' ? null : $runs->where('uuid', $marker['previous'])->first();
        }

        if ($marker['run'] !== null && $marker['run'] !== $run->uuid) {
            return $runs->where('uuid', $marker['run'])->first();
        }

        // Only what was published: a review that stayed off the pull request is not one readers saw.
        return $runs->where('status', ReviewRun::STATUS_FINISHED)
            ->when($marker['at'] !== null, fn ($query) => $query->where('finished_at', '<=', $marker['at']))
            ->get()
            ->filter(fn (ReviewRun $earlier): bool => ReviewContext::isSameCommit($earlier->commit, $marker['commit']))
            ->sortByDesc(fn (ReviewRun $earlier): array => [$earlier->finished_at?->getTimestamp() ?? 0, $earlier->getKey()])
            ->first();
    }

    /**
     * What the marker can say of the review before this one without the database,
     * for when that cannot be read: what this run's own marker said, or the run the
     * description showed, or `unknown`, which a later publish of this run does not
     * take for a first review.
     */
    public function recordedPrevious(ReviewRun $run, string $description): string
    {
        $marker = $this->lastMarker($description);

        return match (true) {
            $marker === null => self::UNKNOWN,
            $marker['run'] === $run->uuid => $marker['previous'] ?? self::UNKNOWN,
            $marker['run'] !== null => $marker['run'],
            default => self::UNKNOWN,
        };
    }

    /**
     * The last of the review's markers in a text, read whole: an earlier one can be quoted.
     *
     * @return array{commit: string, at: CarbonInterface|null, run: string|null, previous: string|null}|null
     */
    protected function lastMarker(string $text): ?array
    {
        preg_match_all(self::MARKER, $text, $markers, PREG_SET_ORDER);
        $marker = array_pop($markers);

        if ($marker === null) {
            return null;
        }

        $attribute = fn (string $name): ?string => preg_match('/\b'.$name.'=(\S+)/', $marker['rest'], $match) === 1 ? $match[1] : null;
        $at = $attribute('at');

        return [
            'commit' => $marker['commit'],
            'at' => $at === null ? null : rescue(fn (): CarbonInterface => Carbon::parse($at), null, false),
            'run' => $attribute('run'),
            'previous' => $attribute('previous'),
        ];
    }

    /**
     * The newest top-level comment that carries the review's marker: where the
     * review was written before it moved into the description.
     *
     * @param  array<int, array<string, mixed>>  $comments
     */
    protected function summaryComment(array $comments): string
    {
        foreach (array_reverse($comments) as $comment) {
            $raw = (string) ($comment['content']['raw'] ?? '');

            if (! isset($comment['parent']) && ! isset($comment['inline']) && preg_match(ReviewContext::REVIEW_MARKER, $raw) === 1) {
                return $raw;
            }
        }

        return '';
    }

    /**
     * @param  array<int, array<string, mixed>>  $comments
     */
    protected function alreadyPosted(ReviewRun $run, array $comments): bool
    {
        foreach ($comments as $comment) {
            if (preg_match(self::RUN_MARKER, (string) ($comment['content']['raw'] ?? ''), $match) === 1 && $match['id'] === $run->uuid) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function findings(ReviewRun $run): array
    {
        return array_values(array_filter($run->findings ?? [], 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    protected function status(array $finding): string
    {
        return strtolower((string) ($finding['status'] ?? 'new'));
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    protected function line(array $finding): string
    {
        $id = trim((string) ($finding['id'] ?? ''));
        $severity = strtoupper(trim((string) ($finding['severity'] ?? '')));
        $title = trim((string) ($finding['title'] ?? ''));
        $path = trim((string) ($finding['path'] ?? ''));
        $line = $finding['line'] ?? null;

        return '**'.implode(' · ', array_filter([$id, $severity])).'** '
            .($title === '' ? 'Untitled finding' : Str::limit($title, 200))
            .($path === '' ? '' : ' — `'.$path.(is_numeric($line) ? ':'.$line : '').'`');
    }

    /**
     * @param  array<int, mixed>  $items
     */
    protected function count(array $items, string $word): string
    {
        return count($items).' '.$word;
    }
}
