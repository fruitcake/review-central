<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FindingVerdictKind;
use App\Models\FindingVerdict;
use App\Models\OpenPullRequest;
use App\Models\ReviewQuestion;
use App\Models\ReviewRun;
use App\Runners\RunConclusion;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * What the team settled on a review, put on the pull request without waiting for
 * the next review: a finding someone dismissed, and the reviewer then agreed to in
 * a short check of its own, holds the merge no longer. One it does not agree to
 * stays open, and the reviewer says why in its thread.
 *
 * The next review would come to the same: a person saying a finding is left on
 * purpose makes it `acknowledged`, and one saying it is wrong makes it
 * `false_positive`, whatever the review thinks of it (parts/follow-up.md). Only a
 * review that is still the pull request's newest is settled here: a newer one
 * read the replies itself.
 *
 * A finding settled here stays settled, as one the next review settled does: a
 * dismissal taken back afterwards does not open it again.
 */
class SettledFindings
{
    public function __construct(protected ReviewPublisher $publisher, protected PullRequestFeedback $feedback, protected RunConclusion $conclusion) {}

    /**
     * The review's open findings that someone dismissed, nobody judged valid, and
     * the reviewer has not been asked about since: a check of them waiting or
     * running counts, so a verdict on another finding asks nothing twice. None on
     * a pull request that is closed, or moved on from the commit reviewed; null
     * where the host cannot say, to try again.
     *
     * @return list<string>|null
     */
    public function pending(ReviewRun $run): ?array
    {
        if (! $this->settles($run)) {
            return [];
        }

        $verdicts = FindingVerdict::query()->where('review_run_id', $run->getKey())->get()->groupBy('finding_id');
        $checks = ReviewQuestion::query()
            ->where('review_run_id', $run->getKey())
            ->whereNotNull('recheck')
            ->where('status', '!=', ReviewQuestion::STATUS_FAILED)
            ->get();
        $pending = [];

        foreach ($run->findings ?? [] as $finding) {
            $id = (string) ($finding['id'] ?? '');
            $given = $verdicts[$id] ?? collect();

            if (! $this->dismissed($given->pluck('verdict')) || ! in_array(strtolower((string) ($finding['status'] ?? 'new')), ReviewPublisher::OPEN, true)) {
                continue;
            }

            // Asked since its last verdict, stored to the second as settling compares it.
            $latest = $given->max('updated_at');
            $asked = $checks->contains(fn (ReviewQuestion $check): bool => in_array($id, $check->recheck ?? [], true) && $check->created_at >= $latest);

            if (! $asked) {
                $pending[] = $id;
            }
        }

        if ($pending === []) {
            return [];
        }

        // A pull request closed or pushed to meanwhile is asked nothing of: the next review checks it.
        return match ($this->isCurrent($run)) {
            true => $pending,
            false => [],
            null => null,
        };
    }

    /**
     * Settles those of the given findings that are still open and dismissed with
     * nobody judging them valid, and publishes the review again: the threads, the
     * tasks, the description and the approval follow, and the commit's build
     * status once nothing holds the merge any more.
     *
     * A finding whose verdicts changed after the reviewer was asked is left: what
     * it agreed to is not what the team says now, and it is asked again.
     *
     * @param  list<string>  $agreed  the findings the reviewer agreed to leave
     * @param  CarbonInterface  $asked  when it was asked
     *                                  Nothing where the host cannot say whether the pull request is still open at
     *                                  that commit: `unverified` then says to try again.
     * @return array{acknowledged: list<string>, false_positive: list<string>, changed: list<string>, unverified: bool, published?: array<string, mixed>}
     */
    public function apply(ReviewRun $run, array $agreed, CarbonInterface $asked): array
    {
        $settled = ['acknowledged' => [], 'false_positive' => [], 'changed' => [], 'unverified' => false];

        if (! $this->settles($run)) {
            return $settled;
        }

        $verdicts = FindingVerdict::query()->where('review_run_id', $run->getKey())->get()->groupBy('finding_id');
        $findings = $run->findings ?? [];

        foreach ($findings as $index => $finding) {
            $id = (string) ($finding['id'] ?? '');
            /** @var Collection<int, FindingVerdictKind> $kinds */
            $kinds = ($verdicts[$id] ?? collect())->pluck('verdict');

            if (! in_array($id, $agreed, true) || ! $this->dismissed($kinds) || ! in_array(strtolower((string) ($finding['status'] ?? 'new')), ReviewPublisher::OPEN, true)) {
                continue;
            }

            // Stored to the second: one given the second it was asked counts as seen.
            if (($verdicts[$id] ?? collect())->contains(fn (FindingVerdict $verdict): bool => $verdict->updated_at > $asked)) {
                $settled['changed'][] = $id;

                continue;
            }

            // Wrong outweighs left on purpose: it is what the team counts the review by.
            $status = $kinds->contains(FindingVerdictKind::Wrong) ? 'false_positive' : 'acknowledged';
            $findings[$index]['status'] = $status;
            // What the review said to an earlier word in the thread is no answer to this one.
            unset($findings[$index]['reply']);
            $settled[$status][] = $id;
        }

        if ($settled['acknowledged'] === [] && $settled['false_positive'] === []) {
            return $settled;
        }

        // A pull request that is closed or pushed to: nothing is changed. One the host
        // cannot say of: nothing yet.
        $current = $this->isCurrent($run);

        if ($current !== true) {
            return ['acknowledged' => [], 'false_positive' => [], 'changed' => $settled['changed'], 'unverified' => $current === null];
        }

        $failOn = $run->fail_on ?? ReviewPublisher::DEFAULT_FAIL_ON;
        $wasFailing = strtoupper((string) $run->result) === 'FAILED';
        $run->findings = $findings;
        $run->result = collect($findings)->contains(fn (array $finding): bool => ReviewPublisher::blocks($finding, $failOn)) ? 'FAILED' : 'PASSED';
        $run->save();

        if ($this->publishes($run) === true) {
            // The points for a person as the review recorded them: the description
            // is anyone's to edit, and is no say in whether the review approves.
            $settled['published'] = $this->publisher->publish($run->repository, $run, 'both', true, $failOn, ['manual_review' => $run->manual_review ?? []]);

            // Only once nothing holds the merge, and only where no other pull
            // request's review of this commit failed: the commit has one status.
            if ($wasFailing && $run->result === 'PASSED' && ! $this->failsElsewhere($run)) {
                $this->conclusion->showAgain($run);
            }
        }

        return $settled;
    }

    /**
     * Whether the team dismissed a finding: someone did, and nobody judged it valid.
     *
     * @param  Collection<int, FindingVerdictKind>  $kinds
     */
    protected function dismissed(Collection $kinds): bool
    {
        return $kinds->isNotEmpty() && ! $kinds->contains(FindingVerdictKind::Valid);
    }

    /**
     * Whether another open pull request still at this same commit, however the
     * host wrote it, has a newest review, no trial, of it that failed: the commit
     * has one status, which a settled review here would turn green over it.
     */
    protected function failsElsewhere(ReviewRun $run): bool
    {
        $others = OpenPullRequest::query()
            ->where('repository_id', $run->repository_id)
            ->where('pull_request_id', '!=', $run->pull_request_id)
            ->get(['pull_request_id', 'commit'])
            ->filter(fn (OpenPullRequest $other): bool => ReviewContext::isSameCommit((string) $other->commit, (string) $run->commit));

        return $others->contains(function (OpenPullRequest $other) use ($run): bool {
            $latest = ReviewRun::query()
                ->where('repository_id', $run->repository_id)
                ->where('pull_request_id', $other->pull_request_id)
                ->whereIn('status', PullRequestFeedback::REPORTED)
                ->where('custom', false)
                ->latest('started_at')
                ->first();

            return $latest !== null && ReviewContext::isSameCommit((string) $latest->commit, (string) $run->commit)
                && strtoupper((string) $latest->result) === 'FAILED';
        });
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
     * connection that posts nothing keeps it here alone. Null where the host's
     * client cannot be had, such as a GitHub App refused its token.
     */
    protected function publishes(ReviewRun $run): ?bool
    {
        if ($run->status !== ReviewRun::STATUS_FINISHED) {
            return false;
        }

        try {
            return $run->repository->sourceControl()->publishes();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Whether the pull request is still open at the commit reviewed, where the
     * review is on it: a merged or declined one has no merge left to hold, and one
     * pushed to has a review coming of code nobody checked here. Null where the
     * host cannot say.
     */
    protected function isCurrent(ReviewRun $run): ?bool
    {
        $publishes = $this->publishes($run);

        if ($publishes !== true) {
            return $publishes === null ? null : true;
        }

        try {
            $pullRequest = $run->repository->sourceControl()->getPullRequest((string) $run->pull_request_id);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        // Nothing to read, as GitHub gives under its rate limit: no answer either.
        if (! is_array($pullRequest) || $pullRequest === []) {
            return null;
        }

        $head = (string) ($pullRequest['source']['commit']['hash'] ?? '');

        return strtoupper((string) ($pullRequest['state'] ?? '')) === 'OPEN' && ReviewContext::isSameCommit($head, (string) $run->commit);
    }
}
