<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ReviewRun;
use App\Services\ReviewHandover;
use App\Services\ReviewLock;
use App\Services\ReviewQuestions;
use App\Services\SettledFindings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Puts what the team settled on a review on its pull request: a dismissed finding
 * stops holding the merge without waiting for the next review. Then the reviewer
 * checks the findings someone called wrong against the code, as the next review
 * would, and says so in the thread where the code does not bear that out.
 *
 * One waiting at a time per review, and never while a review of the branch is
 * running: that review read the findings before this, and would publish over it.
 * A verdict given while one runs queues the next, which reads it.
 */
class ApplySettledFindings implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** A review of the branch that runs for long waits this out. */
    public int $tries = 20;

    /** A host that refuses the publish is not asked again and again: the next review publishes. */
    public int $maxExceptions = 1;

    public int $timeout = 300;

    /** Several verdicts in a row on the review's page come to one job. */
    public int $uniqueFor = 600;

    public function __construct(public int $runId)
    {
        // The reviews' queue, whose workers wait long enough for a publish of many findings.
        $this->onConnection(config('review.container.connection') ?: null)
            ->onQueue(config('review.container.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    public function handle(SettledFindings $settled, ReviewQuestions $questions): void
    {
        $run = ReviewRun::query()->with('repository.tenant')->find($this->runId);

        if ($run === null || ! $settled->settles($run)) {
            return;
        }

        // Its own, so a second delivery of this job can never free the first's lock.
        $holder = "settled-{$run->getKey()}-".Str::random(12);

        if (! ReviewLock::acquire($run->repository, $run->branch, $holder)) {
            $this->release(60);

            return;
        }

        try {
            // Read again under the lock: a job before this one may have just settled it.
            $applied = $settled->apply($run->refresh());
        } finally {
            // A review turned away meanwhile starts now, as after any review, also one
            // of this same commit: nothing was reviewed here.
            ReviewHandover::release($run->repository, $run->branch, '', $holder);
        }

        if ($applied['false_positive'] !== []) {
            $questions->recheck($run, $applied['false_positive']);
        }
    }
}
