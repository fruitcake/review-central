<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            // Who may review a pull request by hand and have it posted: the admins,
            // who works on the repository, or everyone in the tenant.
            $table->string('manual_review', 16)->default('admins')->after('review_forks');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('manual_review');
        });
    }
};
