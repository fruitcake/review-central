<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            // For every repository of the team that does not set its own.
            $table->boolean('security_update_agent')->default(false);
        });

        Schema::table('repositories', function (Blueprint $table) {
            // Null follows the team.
            $table->boolean('security_update_agent')->nullable()->default(null)->change();
        });

        // Off was all there was to say before: now it is the team's default, which is off.
        DB::table('repositories')->where('security_update_agent', false)->update(['security_update_agent' => null]);
    }

    public function down(): void
    {
        DB::table('repositories')->whereNull('security_update_agent')->update(['security_update_agent' => false]);

        Schema::table('repositories', function (Blueprint $table) {
            $table->boolean('security_update_agent')->default(false)->nullable(false)->change();
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('security_update_agent');
        });
    }
};
