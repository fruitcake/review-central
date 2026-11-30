<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ConnectionKind;
use App\Exceptions\ConnectionFailed;
use App\Models\Connection;
use App\Services\SecurityDigest;
use Illuminate\Console\Command;
use Throwable;

/**
 * Posts each team's overview of its security advisories to its notification
 * connections, such as a Slack channel, once a day from nine in the morning in
 * its own time zone. Run every hour: a team is done when its morning comes.
 */
class SendSecurityDigests extends Command
{
    protected $signature = 'review:send-security-digests';

    protected $description = 'Post the daily overview of the security advisories to the notification connections of each team whose morning it is';

    public function handle(SecurityDigest $digest): int
    {
        $posted = 0;

        $connections = Connection::query()->where('kind', ConnectionKind::Notifications)->with('tenant')->get()
            ->filter(fn (Connection $connection): bool => $connection->tenant !== null && SecurityDigest::due($connection));

        foreach ($connections as $connection) {
            $where = "{$connection->name} of {$connection->tenant->name}";

            // One channel that refuses it holds up none of the others; it is tried again next hour.
            try {
                $posted += $digest->send($connection) ? 1 : 0;
            } catch (ConnectionFailed $exception) {
                // Refused for a reason the team has to fix, such as an app not in the channel.
                $this->warn("{$where} refused the overview: {$exception->getMessage()}");
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("The overview could not be posted to {$where}: {$exception->getMessage()}");
            }
        }

        $this->info("Posted {$posted} overview(s).");

        return self::SUCCESS;
    }
}
