<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\SecurityDigest;
use Illuminate\Console\Command;
use Throwable;

/**
 * Posts each team's overview of its security advisories to its Slack channel, once
 * a day from nine in the morning in its own time zone. Run every hour: a team is
 * done when its morning comes.
 */
class SendSecurityDigests extends Command
{
    protected $signature = 'review:send-security-digests';

    protected $description = 'Post the daily overview of the security advisories to the Slack channel of each team whose morning it is';

    public function handle(SecurityDigest $digest): int
    {
        $posted = 0;

        $tenants = Tenant::query()->whereNotNull('slack_webhook_url')->get()
            ->filter(fn (Tenant $tenant): bool => SecurityDigest::due($tenant));

        foreach ($tenants as $tenant) {
            // One team's channel that refuses it holds up none of the others; it is tried again next hour.
            try {
                $posted += $digest->send($tenant) ? 1 : 0;
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("The overview of {$tenant->name} could not be posted: {$exception->getMessage()}");
            }
        }

        $this->info("Posted the overview of {$posted} team(s).");

        return self::SUCCESS;
    }
}
