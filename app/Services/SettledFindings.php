<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FindingVerdictKind;
use App\Models\FindingVerdict;
use App\Models\ReviewRun;
use App\Runners\RunConclusion;
use Illuminate\Support\Collection;
use Throwable;

/**
 * What the team settled on a review, put on the pull request at once rather than
 * by the next review: a finding someone dismissed holds the merge no longer.
 *
 * The next review would come to the same: a person saying a finding is left on
 * purpose makes it `acknowledged`, and one saying it is wrong makes it
 * `false_positive`, whatever the review thinks of it (parts/follow-up.md). Only a
 * review that is still the pull request's newest is settled here: a newer one
 * read the replies itself.
 *
 * A finding settled here keeps the status it had (`settled_from`): when the
 * dismissal is taken back, or someone judges it valid after all, it is open again
 * and holds the merge as before.
 */
class SettledFindings
{
    public function __construct(protected ReviewPublisher $publisher, protected PullRequestFeedback $feedback, protected RunConclusion $conclusion) {}

    /**
     * Settles the review's open findings that someone dismissed and nobody judged
     * valid, opens again those settled here that no longer are, and publishes the
     * review again: the threads, the tasks, the description, the approval and the
     * commit's build status follow.
     *
     * @return array{acknowledged: list<string>, false_positive: list<string>, reopened: list<string>, published?: array<string, mixed>}
     */
    public function apply(ReviewRun $run): array
    {
        $settled = ['acknowledged' => [], 'false_positive' => [], 'reopened' => []];

        if (! $this->settles($run)) {
            return $settled;
        }

        $verdicts = FindingVerdict::query()->where('review_run_id', $run->getKey())->get()->groupBy('finding_id');
        $findings = $run->findings ?? [];

        foreach ($findings as $index => $finding) {
            $id = (string) ($finding['id'] ?? '');
            /** @var Collection<int, FindingVerdictKind> $kinds */
            $kinds = ($verdicts[$id] ?? collect())->pluck('verdict');
            $dismissed = $kinds->isNotEmpty() && ! $kinds->contains(FindingVerdictKind::Valid);
            $from = $finding['settled_from'] ?? null;

            // Settled here, and no longer dismissed by the team: as the review left it.
            if (is_string($from) && ! $dismissed) {
                $findings[$index]['status'] = $from;
                unset($findings[$index]['settled_from']);
                $settled['reopened'][] = $id;

                continue;
            }

            if (! $dismissed || ! in_array(strtolower((string) ($finding['status'] ?? 'new')), ReviewPublisher::OPEN, true)) {
                continue;
            }

            // Wrong outweighs left on purpose: it is what the team counts the review by.
            $status = $kinds->contains(FindingVerdictKind::Wrong) ? 'false_positive' : 'acknowledged';
            $findings[$index]['settled_from'] = strtolower((string) ($finding['status'] ?? 'new'));
            $findings[$index]['status'] = $status;
            // What the review said to an earlier word in the thread is no answer to this one.
            unset($findings[$index]['reply']);
            $settled[$status][] = $id;
        }

        // Nothing that moved, or a pull request that is closed: nothing is changed.
        if (($settled['acknowledged'] === [] && $settled['false_positive'] === [] && $settled['reopened'] === []) || ! $this->isOpen($run)) {
            return ['acknowledged' => [], 'false_positive' => [], 'reopened' => []];
        }

        $failOn = $run->fail_on ?? ReviewPublisher::DEFAULT_FAIL_ON;
        $run->findings = $findings;
        $run->result = collect($findings)->contains(fn (array $finding): bool => ReviewPublisher::blocks($finding, $failOn)) ? 'FAILED' : 'PASSED';
        $run->save();

        if ($this->publishes($run)) {
            // The points for a person as the review recorded them: the description
            // is anyone's to edit, and is no say in whether the review approves.
            $settled['published'] = $this->publisher->publish($run->repository, $run, 'both', true, $failOn, ['manual_review' => $run->manual_review ?? []]);
            $this->conclusion->showAgain($run);
        }

        return $settled;
    }

    /**
     * Whether the review is one whose findings are settled here: on a pull
     * request of a repository still reviewed, no trial, and still the newest of it.
     */
    public function settles(ReviewRun $run): bool
    {
        if ($run->custom || $run->pull_request_id === null || ! in_array($run->status, [ReviewRun::STATUS_FINISHED, ReviewRun::STATUS_UNPUBLISHED], true)
            || $run->repository->trashed()) {
            return false;
        }

        return $this->feedback->latestRun($run->repository, $run->pull_request_id)?->is($run) === true;
    }

    /**
     * Whether the review is on the pull request, for publishing it again: a
     * connection that posts nothing keeps it here alone.
     */
    protected function publishes(ReviewRun $run): bool
    {
        return $run->status === ReviewRun::STATUS_FINISHED && rescue(fn (): bool => $run->repository->sourceControl()->publishes(), false, false);
    }

    /**
     * Whether the pull request is still open, where the review is on it: a merged
     * or declined one has no merge left to hold, and is not written to.
     */
    protected function isOpen(ReviewRun $run): bool
    {
        if (! $this->publishes($run)) {
            return true;
        }

        try {
            $state = $run->repository->sourceControl()->getPullRequest((string) $run->pull_request_id)['state'] ?? null;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return strtoupper((string) $state) === 'OPEN';
    }
}
