<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Repository;
use App\Runners\Security\SecurityUpdate;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Makes the pull request with a repository's security updates: Composer in a
 * sandbox, and the lock file it wrote pushed from the worker.
 *
 * One at a time for a repository: two would push the same branch over each other.
 */
class RunSecurityUpdate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public int $uniqueFor = 3600;

    public function __construct(public int $repositoryId)
    {
        // Above Composer's own limit and Claude's after it, with room for the clone and the push.
        $this->timeout = (int) config('review.security_updates.timeout') + (int) config('review.security_updates.agent_timeout') + 600;
    }

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(SecurityUpdate $update): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        // Removed while the job waited.
        if ($repository !== null) {
            $update->run($repository);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        if ($repository !== null) {
            app(SecurityUpdate::class)->abandon($repository);
        }
    }
}
