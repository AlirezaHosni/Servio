<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssh_keys', function (Blueprint $table) {
            $table->id();
            // Delete a user → their keys go too.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');

            // Stored ENCRYPTED with APP_KEY (see the `encrypted` cast on the model).
            // `text`, not `string`: encryption makes the value ~2-3x longer than the key itself.
            //
            // No passphrase column on purpose: a passphrase is used once (when adding the key)
            // to decrypt it, then thrown away. Storing it next to the key, encrypted with the
            // same APP_KEY, would add zero security and cost 3-6s of bcrypt on EVERY connection.
            $table->text('private_key');

            // Public parts: safe to show in the UI.
            $table->text('public_key');
            $table->string('fingerprint'); // "SHA256:..." like `ssh-keygen -lf`

            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ssh_keys');
    }
};
