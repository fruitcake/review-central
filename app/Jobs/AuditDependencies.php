<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Repository;
use App\Runners\Security\SecurityUpdate;
use App\Services\DependencyAudit;
use App\Services\SecurityRules;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Audits the lock file on a repository's main branch and, for a connection that has
 * the updates opened, sees to the pull request with them. Also checks composer.json
 * there against the team's security rules.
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

    public function handle(DependencyAudit $audit, SecurityUpdate $update, SecurityRules $rules): void
    {
        $repository = Repository::query()->find($this->repositoryId);

        // Removed while the job waited.
        if ($repository === null) {
            return;
        }

        // The team's rules, whatever is done about advisories: a host that does not
        // answer leaves what was found before, and the audit still runs.
        if (SecurityRules::any($repository->tenant) || $repository->security_rule_violations !== null) {
            rescue(fn (): ?array => $rules->check($repository));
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
