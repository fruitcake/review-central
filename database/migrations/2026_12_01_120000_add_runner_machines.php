<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The machines of a tenant's own people that take reviews off the queue of the
 * local runner, and which of them ran a review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('runner_machines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // Whose machine it is, shown with the reviews it does.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // Only the hash: the token is shown once, when the machine is added.
            $table->string('token_hash', 64)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::table('review_runs', function (Blueprint $table) {
            $table->foreignId('runner_machine_id')->nullable()->after('runner')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('review_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('runner_machine_id');
        });

        Schema::dropIfExists('runner_machines');
    }
};
