<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_runs', function (Blueprint $table) {
            // The custom security audit a security review was run for, where it was.
            $table->foreignId('security_audit_id')->nullable()->after('kind')->constrained()->nullOnDelete();
            // The fix a person asked Claude for after it: its state, pull request and note.
            $table->json('audit_fix')->nullable()->after('security_audit_id');
        });
    }

    public function down(): void
    {
        Schema::table('review_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('security_audit_id');
            $table->dropColumn('audit_fix');
        });
    }
};
