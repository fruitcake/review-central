<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The images an agent uploads to show in a pull request's description, such as
 * a screenshot of the change: neither Bitbucket nor GitHub takes one by its API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pull_request_images', function (Blueprint $table) {
            $table->id();
            // The image's address: from its contents and tenant, keyed with the app's
            // secret, so the same file uploaded again has the same one and nobody can
            // guess it. Long and random-looking, as the host's image proxy fetches it
            // without signing in.
            $table->string('key', 40)->unique();
            // Emptied when the tenant is removed: the nightly prune then removes the
            // file, and keeps the record for another try until that worked.
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            // Who uploaded it. Kept when they leave: the image is in the team's pull requests.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The repository as workspace/slug: it may not be added to Review Central yet.
            $table->string('repository');
            $table->string('name');
            // Where the file is: a later change of disk or bucket keeps it found.
            $table->string('disk');
            $table->string('bucket')->nullable();
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pull_request_images');
    }
};
