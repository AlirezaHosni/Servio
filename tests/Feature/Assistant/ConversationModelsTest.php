<?php

namespace Tests\Feature\Assistant;

use App\Enums\ConversationStatus;
use App\Enums\ToolCallStatus;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ToolCall;
use App\Services\Claude\ClaudeResponse;
use App\Services\Claude\TokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_conversation_is_idle(): void
    {
        $conversation = Conversation::factory()->create();

        $this->assertSame(ConversationStatus::Idle, $conversation->refresh()->status);
        $this->assertFalse($conversation->status->isBusy());
    }

    public function test_history_comes_back_in_order_and_unchanged(): void
    {
        $conversation = Conversation::factory()->create();
        $conversation->messages()->create(ConversationMessage::userText('دیسک سرور پر است؟ 🚀'));
        $assistant = ConversationMessage::fromResponse($conversation, new ClaudeResponse(
            id: 'msg_1',
            model: 'claude-opus-5-5',
            content: [
                ['type' => 'thinking', 'thinking' => 'hmm', 'signature' => 'sig'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'list_servers', 'input' => []],
            ],
            stopReason: 'tool_use',
            usage: new TokenUsage(input: 50, output: 10),
        ));

        $this->assertSame([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'دیسک سرور پر است؟ 🚀']]],
            ['role' => 'assistant', 'content' => [
                ['type' => 'thinking', 'thinking' => 'hmm', 'signature' => 'sig'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'list_servers', 'input' => []],
            ]],
        ], $conversation->apiMessages());

        $this->assertSame('tool_use', $assistant->refresh()->stop_reason);
        $this->assertSame(50, $assistant->input_tokens);
    }

    public function test_usage_is_added_up(): void
    {
        $conversation = Conversation::factory()->create();

        $conversation->addUsage(new TokenUsage(input: 100, output: 20, cacheRead: 500));
        $conversation->addUsage(new TokenUsage(input: 30, output: 5, cacheRead: 600, cacheWrite: 40));

        $conversation->refresh();
        $this->assertSame([130, 25, 1100, 40], [
            $conversation->input_tokens, $conversation->output_tokens,
            $conversation->cache_read_tokens, $conversation->cache_write_tokens,
        ]);
    }

    public function test_a_tool_call_waits_for_a_human_by_default(): void
    {
        $toolCall = ToolCall::factory()->create();

        $this->assertSame(ToolCallStatus::PendingApproval, $toolCall->refresh()->status);
        $this->assertFalse($toolCall->status->isResolved());
    }

    public function test_status_and_decision_cannot_be_mass_assigned(): void
    {
        $toolCall = ToolCall::factory()->create();

        $toolCall->update(['status' => 'approved', 'decided_by' => 1, 'result' => 'fake', 'is_error' => true]);

        $toolCall->refresh();
        $this->assertSame(ToolCallStatus::PendingApproval, $toolCall->status);
        $this->assertNull($toolCall->decided_by);
        $this->assertNull($toolCall->result);
    }

    public function test_a_tool_call_becomes_a_tool_result_block(): void
    {
        $toolCall = ToolCall::factory()->create(['tool_use_id' => 'toolu_abc']);
        $toolCall->forceFill(['status' => ToolCallStatus::Rejected, 'result' => 'The user rejected this command.', 'is_error' => true])->save();

        $this->assertSame([
            'type' => 'tool_result',
            'tool_use_id' => 'toolu_abc',
            'content' => 'The user rejected this command.',
            'is_error' => true,
        ], $toolCall->refresh()->toToolResultBlock());
    }

    public function test_deleting_a_conversation_deletes_its_messages_and_tool_calls(): void
    {
        $toolCall = ToolCall::factory()->create();
        $conversation = $toolCall->conversation;

        $conversation->delete();

        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('tool_calls', 0);
    }
}
