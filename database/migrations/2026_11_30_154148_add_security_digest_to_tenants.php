<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            // Whether the daily overview of the security advisories goes to Slack: the
            // bot token of the team's own Slack app, the channel it posts in, and the
            // language it is written in.
            $table->boolean('slack_enabled')->default(false);
            $table->text('slack_bot_token')->nullable();
            $table->string('slack_channel', 100)->nullable();
            $table->string('slack_language', 8)->nullable();
            // When the last overview went, and the advisories it found: the next one
            // tells what is new and what was resolved since.
            $table->timestamp('security_digest_at')->nullable();
            $table->json('security_digest_known')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['slack_enabled', 'slack_bot_token', 'slack_channel', 'slack_language', 'security_digest_at', 'security_digest_known']);
        });
    }
};
