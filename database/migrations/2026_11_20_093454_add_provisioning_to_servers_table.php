<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Servio installed on a server (step 4, part A).
 *
 * A NEW migration instead of editing create_servers_table: that one has already run on
 * your MySQL database. Editing it would change nothing there (and `migrate:fresh` would
 * wipe your data). Migrations are history: add, never rewrite what has run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            // App\Enums\ProvisionStatus. NULL = never provisioned.
            $table->string('provision_status')->nullable()->after('status');
            $table->string('php_version', 5)->nullable()->after('provision_status'); // e.g. "8.4"

            // The latest provisioning task: its log, and how the listener knows which
            // server a finished task belongs to. nullOnDelete: deleting a task never
            // breaks the server row.
            $table->foreignId('provision_task_id')->nullable()->after('php_version')
                ->constrained('tasks')->nullOnDelete();

            $table->timestamp('provisioned_at')->nullable()->after('last_connected_at');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('provision_task_id');
            $table->dropColumn(['provision_status', 'php_version', 'provisioned_at']);
        });
    }
};
