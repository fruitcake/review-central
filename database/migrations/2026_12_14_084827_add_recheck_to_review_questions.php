<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The findings a question has the reviewer check, where it is no question
 * someone asked: those the team called wrong, which the reviewer checks against
 * the code and answers in their threads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_questions', function (Blueprint $table) {
            $table->json('recheck')->nullable()->after('about');
        });
    }

    public function down(): void
    {
        Schema::table('review_questions', function (Blueprint $table) {
            $table->dropColumn('recheck');
        });
    }
};
