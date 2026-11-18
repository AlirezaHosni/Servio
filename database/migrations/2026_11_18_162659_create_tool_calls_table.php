<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every action Claude asked for, and what happened to it.
 *
 * The tool_use block itself is already in conversation_messages.content; this table is the
 * part we need to QUERY and UPDATE: its status, who approved it, which task ran it, the
 * result. It doubles as the audit log: who allowed which command, when, on which server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            // The assistant message that asked for it (one message can ask for several tools).
            $table->foreignId('conversation_message_id')->constrained()->cascadeOnDelete();

            $table->string('tool_use_id', 64)->unique(); // Claude's id (toolu_…), echoed back in the tool_result
            $table->string('name', 64);                  // run_command, list_servers…
            $table->json('input');                       // the arguments Claude chose

            // Safe default: a forgotten status means "wait for a human", never "run it".
            $table->string('status', 32)->default('pending_approval');

            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete(); // the Task that ran it
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();   // e.g. why it was rejected (Claude sees this)

            $table->longText('result')->nullable();      // exactly what we send back to Claude
            $table->boolean('is_error')->default(false); // sent as the tool_result's is_error

            $table->timestamps();

            $table->index(['conversation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_calls');
    }
};
