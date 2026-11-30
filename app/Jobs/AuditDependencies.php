<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Repository;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Audits the lock file on a repository's main branch and, for a connection that has
 * the updates opened, sees to the pull request with them.
 *
 * A job of its own per repository, so a host or Packagist that does not answer
 * is tried again for that repository alone.
 */
class AuditDependencies implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 300;

    public int $timeout = 300;

    public function __construct(public int $repositoryId)
    {
        // The queue of the audits and the updates, which one process works: one
        // after another, on the reviews' connection, whose workers wait long
        // enough for a slow host or a lock file with hundreds of packages.
        $this->onConnection(config('review.container.connection') ?: null)
            ->onQueue(config('review.security_updates.queue'));
    }

    public function handle(DependencyAudit $audit, SecurityUpdate $update): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        // Removed while the job waited.
        if ($repository === null) {
            return;
        }

        // Turned off for its connection: nothing is audited, and a pull request with
        // the updates that is still open is closed.
        if (DependencyAudit::mode($repository) === null) {
            $update->after($repository, ['lock' => null, 'found' => []]);

            return;
        }

        $found = $audit->audit($repository);

        if ($found !== null) {
            $update->after($repository, $found);
        }
    }
}
