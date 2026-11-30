<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the lock files are audited, and whether a pull request with the
     * updates is opened, was a team's setting for a moment. It is the source
     * control connection's: its token reads the lock files and pushes the updates.
     * What a team had set goes to each of its connections that has none of its own.
     */
    public function up(): void
    {
        $teams = DB::table('review_settings')->whereNull('repository_id')->whereIn('security_updates', ['check', 'fix'])->pluck('security_updates', 'tenant_id');

        foreach ($teams as $tenant => $mode) {
            foreach (DB::table('connections')->where('tenant_id', $tenant)->where('kind', 'source_control')->whereIn('driver', ['bitbucket', 'github', 'github-app'])->get(['id', 'settings']) as $connection) {
                $settings = json_decode((string) $connection->settings, true);
                $settings = is_array($settings) ? $settings : [];

                if (! isset($settings['security_updates'])) {
                    DB::table('connections')->where('id', $connection->id)->update(['settings' => json_encode($settings + ['security_updates' => $mode])]);
                }
            }
        }

        Schema::table('review_settings', function (Blueprint $table) {
            $table->dropColumn('security_updates');
        });
    }

    public function down(): void
    {
        Schema::table('review_settings', function (Blueprint $table) {
            $table->string('security_updates', 8)->nullable();
        });
    }
};
