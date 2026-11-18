<?php

namespace App\Models;

use App\Services\Claude\ClaudeResponse;
use Database\Factories\ConversationMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One turn, stored exactly as the API expects it back.
 *
 * `content` is ALWAYS a list of blocks, even for plain text:
 *   [['type' => 'text', 'text' => 'Why is the disk full?']]
 * The API also accepts a bare string, but one shape everywhere = simpler code.
 */
class ConversationMessage extends Model
{
    /** @use HasFactory<ConversationMessageFactory> */
    use HasFactory;

    protected $fillable = ['role', 'content'];

    protected function casts(): array
    {
        return [
            'content' => 'array', // JSON in the DB ↔ PHP array
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class);
    }

    /** Attributes for a message a person typed. */
    public static function userText(string $text): array
    {
        return ['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /** Store Claude's reply, with what that request cost. */
    public static function fromResponse(Conversation $conversation, ClaudeResponse $response): self
    {
        $message = new self(['role' => 'assistant', 'content' => $response->content]);
        $message->conversation()->associate($conversation);
        $message->forceFill([
            'model' => $response->model,
            'stop_reason' => $response->stopReason,
            'input_tokens' => $response->usage->input,
            'output_tokens' => $response->usage->output,
            'cache_read_tokens' => $response->usage->cacheRead,
            'cache_write_tokens' => $response->usage->cacheWrite,
        ])->save();

        return $message;
    }
}
