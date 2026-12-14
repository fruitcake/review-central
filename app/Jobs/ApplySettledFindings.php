<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ReviewRun;
use App\Services\ReviewHandover;
use App\Services\ReviewLock;
use App\Services\ReviewQuestions;
use App\Services\SettledFindings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Puts what the team settled on a review on its pull request, in two steps. First
 * the reviewer checks the findings dismissed since it was last asked, in a short
 * run of its own. Then, with the findings it agreed to, this settles them: they
 * stop holding the merge without waiting for the next review. Where it does not
 * agree, it says why in the thread, and the finding stays open.
 *
 * One waiting at a time per review and step, and never settling while a review of
 * the branch is running: that review read the findings before this, and would
 * publish over it.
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

    /**
     * @param  list<string>|null  $agreed  the findings the reviewer agreed to leave; none yet: ask it
     * @param  string|null  $asked  when it was asked, so a verdict changed since is asked about again
     */
    public function __construct(public int $runId, public ?array $agreed = null, public ?string $asked = null)
    {
        // The reviews' queue, whose workers wait long enough for a publish of many findings.
        $this->onConnection(config('review.container.connection') ?: null)
            ->onQueue(config('review.container.queue'));
    }

    public function uniqueId(): string
    {
        // Each answer its own: a newer one is never dropped for an older still waiting.
        return $this->runId.($this->agreed === null ? '' : '-'.md5(implode(',', $this->agreed).'@'.$this->asked));
    }

    public function handle(SettledFindings $settled, ReviewQuestions $questions): void
    {
        $run = ReviewRun::query()->with('repository.tenant')->find($this->runId);

        if ($run === null || ! $settled->settles($run)) {
            return;
        }

        if ($this->agreed === null) {
            $pending = $settled->pending($run);

            // A host that cannot say whether the pull request is still open at the commit: later.
            if ($pending === null) {
                $this->release(60);

                return;
            }

            $questions->recheck($run, $pending);

            return;
        }

        if ($this->agreed === [] || $this->asked === null) {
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
            $applied = $settled->apply($run->refresh(), $this->agreed, CarbonImmutable::parse($this->asked));
        } finally {
            // A review turned away meanwhile starts now, as after any review, also one
            // of this same commit: nothing was reviewed here.
            ReviewHandover::release($run->repository, $run->branch, '', $holder);
        }

        // What the team changed while the reviewer checked is asked about again.
        if ($applied['changed'] !== []) {
            self::dispatch($run->getKey());
        }

        // A host that cannot say yet: the agreement is kept for a later try.
        if ($applied['unverified']) {
            $this->release(60);
        }
    }
}
