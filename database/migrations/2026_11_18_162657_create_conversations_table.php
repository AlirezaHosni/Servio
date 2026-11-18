<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One chat with the assistant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120)->nullable();          // from the first message
            $table->string('status', 32)->default('idle');     // ConversationStatus
            $table->text('last_error')->nullable();            // why it failed, shown in the UI

            // Running totals of what this chat cost (see TokenUsage). Big integers: a long
            // agent chat re-sends its history every round, so input tokens add up fast.
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cache_read_tokens')->default(0);
            $table->unsignedBigInteger('cache_write_tokens')->default(0);

            $table->timestamps();

            $table->index(['user_id', 'updated_at']); // "my chats, most recent first"
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
