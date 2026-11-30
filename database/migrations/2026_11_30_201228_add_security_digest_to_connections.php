<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            // For a notification connection, such as a Slack channel: when its last
            // security overview went, and the advisories it found, so the next one
            // tells what is new and what was resolved since.
            $table->timestamp('security_digest_at')->nullable();
            $table->json('security_digest_known')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->dropColumn(['security_digest_at', 'security_digest_known']);
        });
    }
};
