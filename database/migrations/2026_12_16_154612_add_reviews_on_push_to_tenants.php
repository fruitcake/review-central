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
            // Off, no repository of the team starts a review by itself; each
            // repository's own switch is kept for when it is on again.
            $table->boolean('reviews_on_push')->default(true)->after('review_forks');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('reviews_on_push');
        });
    }
};
