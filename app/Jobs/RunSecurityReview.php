<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Repository;
use App\Models\SecurityAudit;
use App\Runners\Security\SecurityReview;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reviews a branch for its security, as it stands.
 *
 * Tried once: a second try is a second review, and costs one.
 */
class RunSecurityReview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    /**
     * The custom security audit it runs for, where it does. Declared with its
     * default, not in the constructor: a job queued before it existed is read
     * back without it, and then runs as a security review of everything.
     */
    public ?int $securityAuditId = null;

    public function __construct(
        public int $repositoryId,
        // Null for the repository's main branch, as its host names it.
        public ?string $branch,
        public int $build,
        // When the run was queued, to know how long it waited for a worker.
        public ?int $queuedAt = null,
        ?int $securityAuditId = null,
    ) {
        $this->securityAuditId = $securityAuditId;

        // Above the reviewer's own limit, with room for the clone.
        $this->timeout = (int) config('review.security.timeout') + 600;
    }

    public function handle(SecurityReview $review): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        // Removed while the job waited.
        if ($repository === null) {
            return;
        }

        // Removed while the job waited: the run is closed as one that did not finish.
        $audit = $this->securityAuditId === null ? null : SecurityAudit::query()->find($this->securityAuditId);

        if ($this->securityAuditId !== null && $audit === null) {
            $review->abandon($repository, $this->build);

            return;
        }

        $review->run($repository, $this->branch, $this->build, $this->queuedAt === null ? null : max(0, time() - $this->queuedAt), $audit);
    }

    public function failed(?Throwable $exception): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        if ($repository !== null) {
            app(SecurityReview::class)->abandon($repository, $this->build);
        }
    }
}
