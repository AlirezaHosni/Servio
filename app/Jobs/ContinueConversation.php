<?php

namespace App\Jobs;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Services\Assistant\ConversationLoop;
use App\Services\Claude\ClaudeException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Throwable;

/**
 * Advance one conversation: call Claude, run free tools, until it answers or must wait.
 *
 * Not ShouldBeUnique on purpose: a unique lock left behind by a crashed worker would make
 * the NEXT dispatch silently disappear, leaving the chat stuck in "thinking". Double runs
 * are prevented by the status instead (only a "thinking" conversation is advanced, and
 * entering "thinking" is an atomic claim).
 */
#[Tries(1)] // a retry would call Claude again and double-bill; the user can resend instead
#[Timeout(1800)] // up to max_tool_rounds Claude calls; stays below retry_after (3900)
#[FailOnTimeout]
#[DeleteWhenMissingModels]
class ContinueConversation implements ShouldQueue
{
    use Queueable;

    public function __construct(public Conversation $conversation) {}

    public function handle(ConversationLoop $loop): void
    {
        try {
            $loop->run($this->conversation);
        } catch (ClaudeException $e) {
            $loop->fail($this->conversation, $e->getMessage());
        }
    }

    /** Crashed or killed: never leave a chat "thinking" forever. */
    public function failed(?Throwable $e): void
    {
        if ($this->conversation->fresh()?->status === ConversationStatus::Thinking) {
            app(ConversationLoop::class)->fail($this->conversation, 'The assistant stopped unexpectedly: '.($e?->getMessage() ?: 'unknown error'));
        }
    }
}
