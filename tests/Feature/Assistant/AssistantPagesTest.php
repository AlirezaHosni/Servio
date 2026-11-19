<?php

namespace Tests\Feature\Assistant;

use App\Enums\ConversationStatus;
use App\Enums\ToolCallStatus;
use App\Jobs\ContinueConversation;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Server;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\Assistant\ConversationBusyException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssistantPagesTest extends TestCase
{
    use RefreshDatabase;

    /** A conversation of $owner, paused on a run_command waiting for approval. */
    private function pendingCommand(User $owner): ToolCall
    {
        $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'web-1']);
        $conversation = Conversation::factory()->create(['user_id' => $owner->id]);
        $conversation->forceFill(['status' => ConversationStatus::AwaitingApproval])->save();
        $conversation->messages()->create(ConversationMessage::userText('Is the disk full?'));
        $assistant = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => [
                ['type' => 'thinking', 'thinking' => 'secret scratchpad', 'signature' => 'sig'],
                ['type' => 'text', 'text' => 'Let me **check**.'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'run_command', 'input' => ['server_id' => $server->id, 'script' => 'df -h /', 'reason' => 'Check disk usage']],
            ],
        ]);

        $call = new ToolCall(['tool_use_id' => 'toolu_1', 'name' => 'run_command', 'input' => $assistant->content[2]['input']]);
        $call->conversation()->associate($conversation);
        $call->message()->associate($assistant);
        $call->save();

        return $call;
    }

    private function approveUrl(ToolCall $call, ?Conversation $conversation = null): string
    {
        return '/assistant/'.($conversation ?? $call->conversation)->id."/tool-calls/{$call->id}/approve";
    }

    public function test_the_list_shows_only_my_conversations(): void
    {
        $me = User::factory()->create();
        Conversation::factory()->create(['user_id' => $me->id, 'title' => 'Mine']);
        Conversation::factory()->create(['title' => 'Someone else’s']);

        $this->actingAs($me)->get('/assistant')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Assistant/Index')
                ->has('conversations', 1)
                ->where('conversations.0.title', 'Mine'));
    }

    public function test_starting_a_conversation_queues_the_assistant(): void
    {
        Queue::fake();
        $me = User::factory()->create();

        $response = $this->actingAs($me)->post('/assistant', ['message' => "Why is nginx down?\nthanks"]);

        $conversation = Conversation::sole();
        $response->assertRedirect("/assistant/{$conversation->id}");
        $this->assertSame($me->id, $conversation->user_id);
        $this->assertSame('Why is nginx down?', $conversation->title);
        $this->assertSame(ConversationStatus::Thinking, $conversation->status);
        Queue::assertPushed(ContinueConversation::class);
    }

    public function test_an_empty_message_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())->post('/assistant', ['message' => ''])
            ->assertSessionHasErrors('message');

        $this->assertSame(0, Conversation::count());
    }

    public function test_the_chat_page_hides_thinking_and_tool_results_and_shows_a_card(): void
    {
        $call = $this->pendingCommand($owner = User::factory()->create());

        $this->actingAs($owner)->get("/assistant/{$call->conversation_id}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('Assistant/Show')
                ->where('conversation.status', 'awaiting_approval')
                ->where('conversation.is_busy', true)
                ->has('items', 3) // user text, assistant text, tool card (no thinking)
                ->where('items.0.kind', 'user')
                ->where('items.1.text', 'Let me **check**.')
                ->where('items.2.kind', 'tool')
                ->where('items.2.summary', 'Run a command on web-1 as root')
                ->where('items.2.script', 'df -h /')
                ->where('items.2.needs_decision', true));

        $this->actingAs($owner)->get("/assistant/{$call->conversation_id}")->assertDontSee('secret scratchpad');
    }

    public function test_others_cannot_open_send_to_or_delete_my_conversation(): void
    {
        $call = $this->pendingCommand(User::factory()->create());
        $intruder = User::factory()->create();
        $base = "/assistant/{$call->conversation_id}";

        $this->actingAs($intruder)->get($base)->assertForbidden();
        $this->actingAs($intruder)->post("{$base}/messages", ['message' => 'hi'])->assertForbidden();
        $this->actingAs($intruder)->delete($base)->assertForbidden();
    }

    public function test_only_the_owner_can_approve_or_reject(): void
    {
        $call = $this->pendingCommand(User::factory()->create());
        $teammate = User::factory()->create();

        $this->actingAs($teammate)->post($this->approveUrl($call))->assertForbidden();
        $this->actingAs($teammate)->post(str_replace('/approve', '/reject', $this->approveUrl($call)))->assertForbidden();

        $this->assertSame(ToolCallStatus::PendingApproval, $call->refresh()->status);
        $this->assertSame(0, Task::count());
    }

    public function test_a_tool_call_from_another_conversation_is_not_found(): void
    {
        // Same owner on purpose: the policy passes for both chats, so only scoping can catch it.
        $owner = User::factory()->create();
        $call = $this->pendingCommand($owner);
        $otherChat = Conversation::factory()->create(['user_id' => $owner->id]);

        $this->actingAs($owner)->post($this->approveUrl($call, $otherChat))->assertNotFound();

        $this->assertSame(ToolCallStatus::PendingApproval, $call->refresh()->status);
    }

    public function test_the_owner_can_approve(): void
    {
        Queue::fake(); // the task itself is tested in ConversationLoopTest; here: the HTTP part
        $call = $this->pendingCommand($owner = User::factory()->create());

        $this->actingAs($owner)->from("/assistant/{$call->conversation_id}")
            ->post($this->approveUrl($call))
            ->assertRedirect("/assistant/{$call->conversation_id}");

        $call->refresh();
        $this->assertSame(ToolCallStatus::Running, $call->status);
        $this->assertSame($owner->id, $call->decided_by);
        $this->assertSame('df -h /', $call->task->script);
    }

    public function test_approving_twice_says_it_was_already_decided(): void
    {
        Queue::fake();
        $call = $this->pendingCommand($owner = User::factory()->create());

        $this->actingAs($owner)->post($this->approveUrl($call));
        $this->actingAs($owner)->post($this->approveUrl($call))
            ->assertInertiaFlash('error', 'This command was already approved or rejected.');

        $this->assertSame(1, Task::count());
    }

    public function test_the_owner_can_reject_with_a_note(): void
    {
        Queue::fake();
        $call = $this->pendingCommand($owner = User::factory()->create());

        $this->actingAs($owner)->post(str_replace('/approve', '/reject', $this->approveUrl($call)), ['note' => 'Use ncdu instead']);

        $call->refresh();
        $this->assertSame(ToolCallStatus::Rejected, $call->status);
        $this->assertSame('Use ncdu instead', $call->decision_note);
        $this->assertSame(0, Task::count());
        Queue::assertPushed(ContinueConversation::class); // Claude hears about it
    }

    public function test_sending_while_busy_shows_an_error_and_stores_nothing(): void
    {
        $call = $this->pendingCommand($owner = User::factory()->create());

        $this->actingAs($owner)->post("/assistant/{$call->conversation_id}/messages", ['message' => 'Hello?'])
            ->assertInertiaFlash('error', (new ConversationBusyException)->getMessage());

        $this->assertSame(2, $call->conversation->messages()->count());
    }

    public function test_a_conversation_cannot_be_deleted_while_claude_is_thinking(): void
    {
        $owner = User::factory()->create();
        $conversation = Conversation::factory()->create(['user_id' => $owner->id]);
        $conversation->forceFill(['status' => ConversationStatus::Thinking])->save();

        $this->actingAs($owner)->delete("/assistant/{$conversation->id}");
        $this->assertModelExists($conversation);

        $conversation->forceFill(['status' => ConversationStatus::Idle])->save();
        $this->actingAs($owner)->delete("/assistant/{$conversation->id}")->assertRedirect('/assistant');
        $this->assertModelMissing($conversation);
    }
}
