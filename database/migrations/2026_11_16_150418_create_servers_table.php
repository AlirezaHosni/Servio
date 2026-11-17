<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // restrictOnDelete: the DB refuses to delete a key that servers still use.
            $table->foreignId('ssh_key_id')->constrained()->restrictOnDelete();

            $table->string('name');
            $table->string('ip_address', 45);               // 45 chars fits a full IPv6 address
            $table->unsignedSmallInteger('ssh_port')->default(22);
            $table->string('ssh_user')->default('root');

            // App\Enums\ServerStatus; a string column (not a MySQL ENUM) so adding a
            // status later doesn't need a schema change.
            $table->string('status')->default('new');

            // Trust On First Use: saved on the first successful connection,
            // compared on every connection after that.
            $table->string('host_key_type')->nullable();     // e.g. ssh-ed25519
            $table->string('host_key_fingerprint')->nullable();

            $table->string('os_name')->nullable();           // e.g. "Ubuntu 24.04.1 LTS"
            $table->text('last_error')->nullable();
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'ip_address', 'ssh_port']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servers');
    }
};
