<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ReviewRun;
use App\Runners\Security\SecurityAuditFix;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Has Claude fix what a custom security audit found, and opens the fix as a
 * draft pull request.
 *
 * Tried once: a second try spends a second budget. One at a time for a run.
 */
class RunSecurityAuditFix implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $reviewRunId)
    {
        // Above Claude's own limit, with room for the clone and the push.
        $this->timeout = (int) config('review.security_audits.fix_timeout') + 600;
    }

    public function uniqueId(): string
    {
        return (string) $this->reviewRunId;
    }

    public function handle(SecurityAuditFix $fix): void
    {
        $run = ReviewRun::query()->find($this->reviewRunId);

        // Removed while the job waited.
        if ($run !== null) {
            $fix->run($run);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $run = ReviewRun::query()->find($this->reviewRunId);

        if ($run !== null) {
            app(SecurityAuditFix::class)->abandon($run);
        }
    }
}
