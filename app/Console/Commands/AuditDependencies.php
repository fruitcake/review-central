<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AuditDependencies as AuditJob;
use App\Models\Repository;
use App\Models\ReviewSetting;
use App\Services\DependencyAudit;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Has the lock file on every repository's main branch checked against
 * Packagist's security advisories, for the teams that have that done, so an
 * advisory published today shows up for a repository nobody pushed to.
 */
class AuditDependencies extends Command
{
    protected $signature = 'review:audit-dependencies';

    protected $description = 'Check the composer.lock on each main branch against the security advisories, for the teams that have it done';

    public function handle(): int
    {
        $tenants = ReviewSetting::query()->whereNull('repository_id')
            ->whereIn('security_updates', [DependencyAudit::CHECK, DependencyAudit::FIX])
            ->pluck('tenant_id');

        $queued = 0;

        // Also one whose team turned it off while a pull request with the updates
        // was open: the job closes that, and audits nothing.
        $repositories = Repository::query()
            ->where(fn (Builder $query) => $query->whereIn('tenant_id', $tenants)->orWhereNotNull('security_update_status'))
            ->pluck('id');

        foreach ($repositories as $id) {
            AuditJob::dispatch((int) $id);
            $queued++;
        }

        $this->info("Queued an audit for {$queued} repository(ies).");

        return self::SUCCESS;
    }
}
