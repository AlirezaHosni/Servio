<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every turn of a conversation, EXACTLY as the API expects it back.
 *
 * Each request to Claude sends the whole history again, and the API validates it: tool
 * results must match earlier tool_use ids, thinking blocks must come back unchanged with
 * their signature… So `content` holds the raw blocks as JSON, not our own interpretation.
 *
 * Note: "user" messages include the tool results we send back (that's how the API models
 * it), not only what a person typed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);              // user | assistant
            $table->json('content');                 // list of blocks: text, thinking, tool_use, tool_result…

            // Only for assistant messages (what the API reported for that one request):
            $table->string('model', 64)->nullable();
            $table->string('stop_reason', 32)->nullable();   // end_turn, tool_use, max_tokens, refusal…
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('cache_read_tokens')->nullable();
            $table->unsignedInteger('cache_write_tokens')->nullable();

            $table->timestamps();

            $table->index(['conversation_id', 'id']); // load the history in order
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_messages');
    }
};
