<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Repository;
use App\Services\SecurityRules;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks composer.json on a repository's main branch against its team's
 * security rules, now rather than with the nightly audit: after the rules
 * changed. A request to the host, and nothing run.
 */
class CheckSecurityRules implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $repositoryId)
    {
        // Beside the audits, on the queue they share.
        $this->onConnection(config('review.container.connection') ?: null)
            ->onQueue(config('review.security_updates.queue'));
    }

    public function handle(SecurityRules $rules): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        if ($repository !== null) {
            $rules->check($repository);
        }
    }
}
