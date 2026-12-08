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
            // The image's address: long and random, as the host's image proxy fetches it without signing in.
            $table->string('key', 40)->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // Who asked for it, for the pull request under their name.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The repository as workspace/slug: it may not be added to Review Central yet.
            $table->string('repository');
            $table->string('name');
            // Empty until the file is uploaded. The disk it went to: a later change of disk keeps it found.
            $table->string('disk')->nullable();
            $table->string('path')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pull_request_images');
    }
};
