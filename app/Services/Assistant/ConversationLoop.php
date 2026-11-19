<?php

namespace App\Services\Assistant;

use App\Enums\ConversationStatus;
use App\Enums\ToolCallStatus;
use App\Jobs\ContinueConversation;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ToolCall;
use App\Services\Assistant\Tools\RunsImmediately;
use App\Services\Assistant\Tools\ToolResult;
use App\Services\Claude\ClaudeGateway;
use App\Services\Claude\ClaudeRequest;
use Illuminate\Support\Str;
use Throwable;

/**
 * The agent loop, as a state machine stored in the database.
 *
 *   user message ─► [job] run(): ask Claude ─► answer?          → idle
 *                                  ▲          └► tools?
 *                                  │               free tools → run now ─┐
 *                                  └──────── results ◄───────────────────┘
 *                                             risky tool → pending → awaiting_approval, job ENDS
 *
 * A human decision (ToolApprovals) later resumes it with a new job. No PHP process ever waits.
 */
class ConversationLoop
{
    public function __construct(
        private readonly ClaudeGateway $claude,
        private readonly ToolRegistry $tools,
    ) {}

    /**
     * A person typed a message. Refused while the loop is running or paused.
     *
     * @throws ConversationBusyException
     */
    public function sendUserMessage(Conversation $conversation, string $text): void
    {
        // Claim the conversation in ONE atomic UPDATE: two quick clicks (or two tabs) can't
        // both start a loop. Only the request that changed the row continues.
        $claimed = Conversation::whereKey($conversation->getKey())
            ->whereNotIn('status', [ConversationStatus::Thinking->value, ConversationStatus::AwaitingApproval->value])
            ->update(['status' => ConversationStatus::Thinking->value, 'last_error' => null, 'updated_at' => now()]);

        if ($claimed === 0) {
            throw new ConversationBusyException;
        }

        $conversation->messages()->create(ConversationMessage::userText($text));

        if (blank($conversation->title)) {
            $conversation->forceFill(['title' => Str::limit(trim(strtok(trim($text), "\n")), 80)])->save();
        }

        ContinueConversation::dispatch($conversation);
    }

    /**
     * One job's work: ask Claude, run free tools, repeat, until Claude answers, a tool needs
     * a human, or the round limit is hit.
     */
    public function run(Conversation $conversation): void
    {
        $conversation->refresh();

        // Stale or duplicate job: only a conversation in "thinking" may be advanced.
        if ($conversation->status !== ConversationStatus::Thinking) {
            return;
        }

        $maxRounds = (int) config('services.anthropic.max_tool_rounds');

        while (true) {
            if ($this->roundsSinceUserSpoke($conversation) >= $maxRounds) {
                $this->fail($conversation, "Stopped after {$maxRounds} tool rounds without a final answer (a safety limit). Send a message to continue.");

                return;
            }

            $response = $this->claude->send(new ClaudeRequest(
                messages: $conversation->apiMessages(),
                system: AssistantPrompt::SYSTEM,
                tools: $this->tools->definitions(),
            ));

            $assistant = ConversationMessage::fromResponse($conversation, $response);
            $conversation->addUsage($response->usage);

            if ($response->toolUses() === []) {
                $response->stopReason === 'max_tokens'
                    ? $this->fail($conversation, 'The reply was cut off because it hit the max tokens limit.')
                    : $this->setStatus($conversation, ConversationStatus::Idle);

                return;
            }

            // If the reply was cut off mid-way, a tool_use block may be incomplete: never run it.
            $cutOff = $response->stopReason !== 'tool_use';

            foreach ($response->toolUses() as $toolUse) {
                $this->recordToolCall($conversation, $assistant, $toolUse, $cutOff);
            }

            if ($assistant->toolCalls()->where('status', ToolCallStatus::PendingApproval->value)->exists()) {
                // Pause. The job ends here; ToolApprovals resumes later.
                $this->setStatus($conversation, ConversationStatus::AwaitingApproval);

                return;
            }

            $this->appendToolResults($conversation, $assistant);

            if ($cutOff) {
                $this->fail($conversation, 'The reply was cut off before a tool call was complete, so it was not run.');

                return;
            }
        }
    }

    /**
     * Every tool_use must get a tool_result in the next message, in one go. Called once all
     * tool calls of $assistant are resolved.
     */
    public function appendToolResults(Conversation $conversation, ConversationMessage $assistant): void
    {
        $blocks = $assistant->toolCalls()->orderBy('id')->get()
            ->map(fn (ToolCall $call) => $call->toToolResultBlock())
            ->all();

        $conversation->messages()->create(['role' => 'user', 'content' => $blocks]);
    }

    public function fail(Conversation $conversation, string $error): void
    {
        $conversation->forceFill(['status' => ConversationStatus::Failed, 'last_error' => $error])->save();
    }

    private function setStatus(Conversation $conversation, ConversationStatus $status): void
    {
        $conversation->forceFill(['status' => $status])->save();
    }

    /** @param array{id: string, name: string, input?: array<string, mixed>} $toolUse */
    private function recordToolCall(Conversation $conversation, ConversationMessage $assistant, array $toolUse, bool $cutOff): void
    {
        $call = new ToolCall([
            'tool_use_id' => $toolUse['id'],
            'name' => $toolUse['name'],
            'input' => $toolUse['input'] ?? [],
        ]);
        $call->conversation()->associate($conversation);
        $call->message()->associate($assistant);

        $tool = $this->tools->find($toolUse['name']);
        $user = $conversation->user;

        $result = match (true) {
            $cutOff => ToolResult::error('Your reply was cut off before this tool call was complete, so it was not run.'),
            $tool === null => ToolResult::error("Unknown tool \"{$toolUse['name']}\"."),
            ($error = $tool->validate($call->input, $user)) !== null => ToolResult::error($error),
            $tool instanceof RunsImmediately => $this->runSafely($tool, $call->input, $user),
            default => null, // a RunsAsTask tool: stays pending_approval (the safe default)
        };

        if ($result !== null) {
            $call->forceFill([
                'status' => $result->isError ? ToolCallStatus::Failed : ToolCallStatus::Completed,
                'result' => $result->content,
                'is_error' => $result->isError,
            ]);
        }

        $call->save();
    }

    private function runSafely(RunsImmediately $tool, array $input, $user): ToolResult
    {
        try {
            return $tool->run($input, $user);
        } catch (Throwable $e) {
            report($e);

            return ToolResult::error('The tool failed: '.$e->getMessage());
        }
    }

    /**
     * How many times Claude answered since the person last typed something. Tool results are
     * also "user" messages, so look for a user message with a TEXT block.
     */
    private function roundsSinceUserSpoke(Conversation $conversation): int
    {
        $rounds = 0;

        foreach ($conversation->messages()->get(['role', 'content'])->reverse() as $message) {
            if ($message->role === 'assistant') {
                $rounds++;
            } elseif (collect($message->content)->contains('type', 'text')) {
                break;
            }
        }

        return $rounds;
    }
}
