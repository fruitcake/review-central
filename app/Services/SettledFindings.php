<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FindingVerdictKind;
use App\Models\FindingVerdict;
use App\Models\ReviewRun;
use Illuminate\Support\Collection;

/**
 * What the team settled on a review, put on the pull request at once rather than
 * by the next review: a finding someone dismissed holds the merge no longer.
 *
 * The next review would come to the same: a person saying a finding is left on
 * purpose makes it `acknowledged`, and one saying it is wrong makes it
 * `false_positive`, whatever the review thinks of it (parts/follow-up.md). Only a
 * review that is still the pull request's newest is settled here: a newer one
 * read the replies itself.
 */
class SettledFindings
{
    public function __construct(protected ReviewPublisher $publisher, protected PullRequestFeedback $feedback) {}

    /**
     * Settles the review's open findings that someone dismissed and nobody judged
     * valid, and publishes the review again: the threads, the tasks, the
     * description and the approval follow.
     *
     * @return array{acknowledged: list<string>, false_positive: list<string>, published?: array<string, mixed>}
     */
    public function apply(ReviewRun $run): array
    {
        $settled = ['acknowledged' => [], 'false_positive' => []];

        if (! $this->settles($run)) {
            return $settled;
        }

        $verdicts = FindingVerdict::query()->where('review_run_id', $run->getKey())->get()->groupBy('finding_id');
        $findings = $run->findings ?? [];

        foreach ($findings as $index => $finding) {
            $id = (string) ($finding['id'] ?? '');
            /** @var Collection<int, FindingVerdictKind> $kinds */
            $kinds = ($verdicts[$id] ?? collect())->pluck('verdict');

            if (! in_array(strtolower((string) ($finding['status'] ?? 'new')), ReviewPublisher::OPEN, true)
                || $kinds->isEmpty() || $kinds->contains(FindingVerdictKind::Valid)) {
                continue;
            }

            // Wrong outweighs left on purpose: it is what the team counts the review by.
            $status = $kinds->contains(FindingVerdictKind::Wrong) ? 'false_positive' : 'acknowledged';
            $findings[$index]['status'] = $status;
            $settled[$status][] = $id;
        }

        if ($settled['acknowledged'] === [] && $settled['false_positive'] === []) {
            return $settled;
        }

        $failOn = $run->fail_on ?? ReviewPublisher::DEFAULT_FAIL_ON;
        $run->findings = $findings;
        $run->result = collect($findings)->contains(fn (array $finding): bool => ReviewPublisher::blocks($finding, $failOn)) ? 'FAILED' : 'PASSED';
        $run->save();

        // A connection that posts nothing keeps the review here alone.
        if ($run->status === ReviewRun::STATUS_FINISHED && rescue(fn (): bool => $run->repository->sourceControl()->publishes(), false, false)) {
            $settled['published'] = $this->publisher->publish($run->repository, $run, 'both', true, $failOn);
        }

        return $settled;
    }

    /**
     * Whether the review is one whose findings are settled here: on a pull
     * request, no trial, and still the newest of it.
     */
    public function settles(ReviewRun $run): bool
    {
        if ($run->custom || $run->pull_request_id === null || ! in_array($run->status, [ReviewRun::STATUS_FINISHED, ReviewRun::STATUS_UNPUBLISHED], true)) {
            return false;
        }

        return $this->feedback->latestRun($run->repository, $run->pull_request_id)?->is($run) === true;
    }
}
