<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether each review also leaves a comment on the pull request with what that
 * review found: a team's own choice, under its review defaults. Empty is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_settings', function (Blueprint $table) {
            $table->string('run_comments', 5)->nullable()->after('turn_model');
        });
    }

    public function down(): void
    {
        Schema::table('review_settings', function (Blueprint $table) {
            $table->dropColumn('run_comments');
        });
    }
};
