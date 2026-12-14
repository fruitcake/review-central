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
            // What every repository of the team has to set in its own configuration,
            // such as Composer's cooldown: see SecurityRules.
            $table->json('security_rules')->nullable();
        });

        Schema::table('repositories', function (Blueprint $table) {
            // What its main branch's composer.json does not set of the team's rules, as last checked.
            $table->json('security_rule_violations')->nullable();
            $table->timestamp('security_rules_checked_at')->nullable();
            // The rules that check was of: one of other rules says nothing of these.
            $table->string('security_rules_checked_for', 32)->nullable();
            // The pull request that sets them, once someone asked for one.
            $table->unsignedBigInteger('security_rules_pull_request')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('security_rules');
        });

        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn(['security_rule_violations', 'security_rules_checked_at', 'security_rules_checked_for', 'security_rules_pull_request']);
        });
    }
};
