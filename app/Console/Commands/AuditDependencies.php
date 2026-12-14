<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ConnectionKind;
use App\Jobs\AuditDependencies as AuditJob;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Tenant;
use App\Services\DependencyAudit;
use App\Services\SecurityRules;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Has the lock file on every repository's main branch checked against
 * Packagist's security advisories, for the connections that have that done, so an
 * advisory published today shows up for a repository nobody pushed to.
 */
class AuditDependencies extends Command
{
    protected $signature = 'review:audit-dependencies';

    protected $description = 'Check the composer.lock on each main branch against the security advisories, for the connections that have it done, and composer.json against the team\'s security rules';

    public function handle(): int
    {
        // A connection's settings are kept as one value, so they are read here.
        $connections = Connection::query()->where('kind', ConnectionKind::SourceControl)->get()
            ->filter(fn (Connection $connection): bool => in_array($connection->setting(DependencyAudit::SETTING), [DependencyAudit::CHECK, DependencyAudit::FIX], true))
            ->modelKeys();

        $queued = 0;

        // Also one whose connection turned it off while a pull request with the updates
        // was open: the job closes that, and audits nothing. And every repository of a
        // team with security rules, which the job checks composer.json of.
        $teams = Tenant::query()->whereNotNull('security_rules')->get()->filter(SecurityRules::any(...))->modelKeys();
        $repositories = Repository::query()
            ->where(fn (Builder $query) => $query->whereIn('connection_id', $connections)
                ->orWhereNotNull('security_update_status')
                ->orWhereIn('tenant_id', $teams)
                ->orWhereNotNull('security_rule_violations'))
            ->pluck('id');

        foreach ($repositories as $id) {
            AuditJob::dispatch((int) $id);
            $queued++;
        }

        $this->info("Queued an audit for {$queued} repository(ies).");

        return self::SUCCESS;
    }
}
