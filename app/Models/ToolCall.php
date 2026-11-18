<?php

namespace App\Models;

use App\Enums\ToolCallStatus;
use Database\Factories\ToolCallFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One action Claude asked for, and what happened to it (also the audit log).
 */
class ToolCall extends Model
{
    /** @use HasFactory<ToolCallFactory> */
    use HasFactory;

    // What Claude asked for. Everything about the DECISION and the RESULT (status,
    // decided_by, task_id, result…) is set only by our code, with forceFill.
    protected $fillable = ['tool_use_id', 'name', 'input'];

    protected $attributes = [
        'status' => 'pending_approval', // same safe default as the column
    ];

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'status' => ToolCallStatus::class,
            'is_error' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** The assistant message whose tool_use block this is. */
    public function message(): BelongsTo
    {
        return $this->belongsTo(ConversationMessage::class, 'conversation_message_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The block we send back to Claude for this call: same tool_use_id, our result.
     *
     * @return array{type: string, tool_use_id: string, content: string, is_error: bool}
     */
    public function toToolResultBlock(): array
    {
        return [
            'type' => 'tool_result',
            'tool_use_id' => $this->tool_use_id,
            'content' => (string) $this->result,
            'is_error' => $this->is_error,
        ];
    }
}
