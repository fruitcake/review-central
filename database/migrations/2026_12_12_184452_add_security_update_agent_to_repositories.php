<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            // Where Composer finds no update that fits composer.json, Claude is
            // asked to make one, with a budget: a draft pull request.
            $table->boolean('security_update_agent')->default(false);
            // The advisories Claude was last asked about, so it is asked once for them.
            $table->string('security_update_agent_for', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn(['security_update_agent', 'security_update_agent_for']);
        });
    }
};
