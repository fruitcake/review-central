<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Repository;
use App\Models\ReviewRun;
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
     * @return string what happened, for the run's log
     */
    public function post(Repository $repository, ReviewRun $run, array $comments): string
    {
        if (! self::wanted($repository)) {
            return 'off';
        }

        if ($this->alreadyPosted($run, $comments)) {
            return 'already posted';
        }

        try {
            $repository->sourceControl()->addPullRequestComment((string) $run->pull_request_id, $this->body($repository, $run));
        } catch (Throwable $exception) {
            report($exception);

            return 'failed: '.$exception->getMessage();
        }

        return 'posted';
    }

    /**
     * The comment, whole.
     */
    public function body(Repository $repository, ReviewRun $run): string
    {
        $previous = $this->previousRun($run);
        $sourceControl = $repository->sourceControl();
        $commit = fn (string $sha): string => '[`'.substr($sha, 0, 8).'`]('.$sourceControl->commitUrl($sha).')';

        $lines = [
            '### AI review of '.$commit($run->commit),
            '',
            '**Result:** '.ReviewPublisher::verdictInWords($run)
                .($previous === null ? ' · the first review' : ' · since '.$commit($previous->commit)
                    .($previous->result !== $run->result ? ', was '.ReviewPublisher::verdictInWords($previous) : '')),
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
        $lines[] = '[//]: # (ai-review-run id='.$run->getKey().')';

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
            } elseif ($isOpen && in_array($was, ReviewPublisher::RESOLVED, true)) {
                $delta['reopened'][] = $finding;
            } elseif (in_array($now, ReviewPublisher::RESOLVED, true) && in_array($was, ReviewPublisher::OPEN, true)) {
                $delta['resolved'][] = $finding;
            }
        }

        return $delta;
    }

    /**
     * The review of the same pull request that finished before this one.
     */
    public function previousRun(ReviewRun $run): ?ReviewRun
    {
        // A branch's security review names no pull request, so a pull request's
        // number alone keeps to the reviews of the pull request.
        if ($run->pull_request_id === null) {
            return null;
        }

        return ReviewRun::query()
            ->where('repository_id', $run->repository_id)
            ->where('pull_request_id', $run->pull_request_id)
            ->where('status', ReviewRun::STATUS_FINISHED)
            // A trial or a security review of its own is not the pull request's review.
            ->where('custom', false)
            ->whereKeyNot($run->getKey())
            ->whereNotNull('finished_at')
            ->when($run->finished_at !== null, fn ($query) => $query->where('finished_at', '<=', $run->finished_at))
            ->latest('finished_at')
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $comments
     */
    protected function alreadyPosted(ReviewRun $run, array $comments): bool
    {
        foreach ($comments as $comment) {
            if (preg_match(self::RUN_MARKER, (string) ($comment['content']['raw'] ?? ''), $match) === 1 && $match['id'] === (string) $run->getKey()) {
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
