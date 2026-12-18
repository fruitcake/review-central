<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A note on whose turn it is used to move an open pull request's last change to
 * when the note was written. It no longer does: this puts the ones it moved back
 * to when the pull request last changed on its host.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('open_pull_requests')
            ->whereNotNull('source_updated_on')
            ->whereNotNull('updated_at')
            ->select(['id', 'source_updated_on', 'updated_at'])
            ->orderBy('id')
            ->chunkById(500, function ($records): void {
                foreach ($records as $record) {
                    $host = rescue(fn () => Carbon::parse($record->source_updated_on)->utc(), null, false);

                    // Only one written here later than the host's last change; a minute's room for the delivery.
                    if ($host !== null && Carbon::parse($record->updated_at)->utc()->greaterThan($host->copy()->addMinute())) {
                        DB::table('open_pull_requests')->where('id', $record->id)->update(['updated_at' => $host->format('Y-m-d H:i:s')]);
                    }
                }
            });
    }
};
