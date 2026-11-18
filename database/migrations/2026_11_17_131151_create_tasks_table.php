<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();

            // Who started it (audit trail). nullOnDelete: deleting a user keeps the history.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('name');              // "Run command", "Deploy example.com", …
            $table->longText('script');          // EXACTLY what was sent to the server

            $table->string('status')->default('pending');  // App\Enums\TaskStatus
            $table->integer('exit_code')->nullable();      // 0 = success (Unix convention)

            // longText (up to 4 GB in MySQL), not text (64 KB): a provisioning log can be big.
            // Nullable because MySQL doesn't allow a DEFAULT on TEXT/BLOB columns.
            $table->longText('output')->nullable();

            $table->unsignedInteger('timeout')->default(600);  // seconds
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            // "Latest tasks for this server" is the most common query.
            $table->index(['server_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
