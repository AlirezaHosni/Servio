<?php

namespace App\Models;

use App\Enums\ConversationStatus;
use App\Services\Claude\TokenUsage;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One chat with the Servio assistant. Its status is the state of the agent loop.
 */
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory;

    // Only the title is user-editable. status, last_error and token totals are set by the
    // agent loop with forceFill: a request can never set them.
    protected $fillable = ['title'];

    protected $attributes = [
        'status' => 'idle',
    ];

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The history, oldest first: the order the API needs. */
    public function messages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class)->orderBy('id');
    }

    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class);
    }

    /**
     * Add one request's usage to the running totals, in SQL (increment), not in PHP:
     * no read-modify-write, so two jobs can't overwrite each other's numbers.
     */
    public function addUsage(TokenUsage $usage): void
    {
        $this->incrementEach([
            'input_tokens' => $usage->input,
            'output_tokens' => $usage->output,
            'cache_read_tokens' => $usage->cacheRead,
            'cache_write_tokens' => $usage->cacheWrite,
        ]);
    }

    /**
     * The history in the shape the API wants: [['role' => …, 'content' => [blocks]], …]
     *
     * @return list<array{role: string, content: list<array<string, mixed>>}>
     */
    public function apiMessages(): array
    {
        return $this->messages()
            ->get(['role', 'content'])
            ->map(fn (ConversationMessage $message) => ['role' => $message->role, 'content' => $message->content])
            ->all();
    }
}
