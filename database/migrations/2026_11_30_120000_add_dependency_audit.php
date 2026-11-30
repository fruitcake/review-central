<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What Packagist's advisories say about the composer.lock on a repository's
        // main branch, replaced as a whole by every audit.
        Schema::create('repository_vulnerabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            // main, or production: what the commit that is live has, kept apart
            // also where it runs the main branch's lock file.
            $table->string('target', 16)->default('main');
            $table->string('package');
            $table->string('version', 64);
            $table->boolean('is_dev')->default(false);
            $table->string('advisory_id', 64);
            $table->string('cve', 32)->nullable();
            $table->text('title');
            $table->string('severity', 16)->nullable();
            $table->text('link')->nullable();
            $table->text('affected_versions');
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();

            $table->index('repository_id');
        });

        Schema::table('repositories', function (Blueprint $table) {
            $table->timestamp('audited_at')->nullable();
            // The environment that is live, where the host has several to choose
            // from; and the commit it runs, when that was deployed, and whether its
            // lock file is another than the main branch's: null while that is not known.
            $table->string('production_environment')->nullable();
            $table->string('production_commit', 40)->nullable();
            $table->timestamp('production_deployed_at')->nullable();
            $table->boolean('production_differs')->nullable();
            // queued, open, impossible, closed or failed: how the pull request with
            // the updates stands, with its number and what there is to say about it.
            $table->string('security_update_status', 16)->nullable();
            $table->unsignedInteger('security_update_pull_request')->nullable();
            $table->text('security_update_note')->nullable();
            // The lock file and the advisories the last attempt was made for.
            $table->string('security_update_key', 64)->nullable();
            $table->timestamp('security_update_at')->nullable();
        });

        Schema::table('review_settings', function (Blueprint $table) {
            // Off, check or fix: whether the lock files are audited every day, and
            // whether a pull request with the updates is opened.
            $table->string('security_updates', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repository_vulnerabilities');

        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn(['audited_at', 'production_environment', 'production_commit', 'production_deployed_at', 'production_differs', 'security_update_status', 'security_update_pull_request', 'security_update_note', 'security_update_key', 'security_update_at']);
        });

        Schema::table('review_settings', function (Blueprint $table) {
            $table->dropColumn('security_updates');
        });
    }
};
