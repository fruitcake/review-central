<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            // What this repository has done about advisories where that is not what
            // its connection has done: off, check or fix. Null follows the connection.
            $table->string('security_updates', 8)->nullable();
            // A person asked for the pull request with the updates where the
            // setting opens none: kept up until it is merged or closed.
            $table->boolean('security_update_asked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn(['security_updates', 'security_update_asked']);
        });
    }
};
