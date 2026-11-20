<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The OS as data, not just a display name: ID and VERSION_ID from /etc/os-release.
 *
 * os_name ("Ubuntu 24.04.1 LTS") is for people. Code must not parse that string to decide
 * things, so the connection test now also stores the machine-readable parts. Provisioning
 * uses them to refuse an unsupported OS BEFORE anything runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('os_id', 32)->nullable()->after('os_name');        // e.g. "ubuntu", "debian", "rocky"
            $table->string('os_version', 16)->nullable()->after('os_id');     // e.g. "24.04"
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['os_id', 'os_version']);
        });
    }
};
