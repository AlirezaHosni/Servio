<?php

namespace Tests\Feature\Tasks;

use App\Enums\TaskStatus;
use App\Http\Controllers\TaskOutputController;
use App\Jobs\RunTask;
use App\Models\Conversation;
use App\Models\Server;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TaskPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_run_command_records_a_task_and_opens_its_page(): void
    {
        Queue::fake();
        $server = Server::factory()->create();

        $response = $this->actingAs($server->user)
            ->post("/servers/{$server->id}/tasks", ['command' => "uptime\ndf -h /"]);

        $task = Task::sole();
        $response->assertRedirect("/servers/{$server->id}/tasks/{$task->id}");
        $this->assertSame('Run: uptime', $task->name);
        $this->assertSame("uptime\ndf -h /", $task->script);
        $this->assertTrue($task->user->is($server->user));
        Queue::assertPushed(RunTask::class);
    }

    public function test_an_empty_command_is_rejected(): void
    {
        $server = Server::factory()->create();

        $this->actingAs($server->user)->post("/servers/{$server->id}/tasks", ['command' => ''])
            ->assertSessionHasErrors('command');
    }

    public function test_others_cannot_run_view_or_read_tasks(): void
    {
        Queue::fake();
        $task = Task::factory()->create();
        $intruder = User::factory()->create();
        $base = "/servers/{$task->server_id}/tasks";

        $this->actingAs($intruder)->post($base, ['command' => 'id'])->assertForbidden();
        $this->actingAs($intruder)->get("{$base}/{$task->id}")->assertForbidden();
        $this->actingAs($intruder)->get("{$base}/{$task->id}/output")->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_a_task_is_only_reachable_through_its_own_server(): void
    {
        // Same owner, two servers: task belongs to A, URL says B.
        $user = User::factory()->create();
        $serverA = Server::factory()->for($user)->create();
        $serverB = Server::factory()->for($user)->create();
        $task = Task::factory()->for($serverA)->create();

        $this->actingAs($user)->get("/servers/{$serverB->id}/tasks/{$task->id}")->assertNotFound();
        $this->actingAs($user)->get("/servers/{$serverB->id}/tasks/{$task->id}/output")->assertNotFound();
    }

    public function test_task_page_has_the_script_but_not_the_output(): void
    {
        $task = Task::factory()->create(['script' => 'uptime']);
        $task->appendOutput('secret-looking output');

        $this->actingAs($task->server->user)
            ->get("/servers/{$task->server_id}/tasks/{$task->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tasks/Show')
                ->where('task.script', 'uptime')
                ->missing('task.output')
            );
    }

    /** A tool call in $conversation that started $task (what ToolApprovals does on approve). */
    private function startedByAssistant(Task $task, Conversation $conversation): ToolCall
    {
        $call = new ToolCall(['tool_use_id' => 'toolu_'.$task->id, 'name' => 'run_command', 'input' => ['script' => $task->script]]);
        $call->conversation()->associate($conversation);
        $call->message()->associate($conversation->messages()->create(['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Checking.']]]));
        $call->task()->associate($task);
        $call->save();

        return $call;
    }

    public function test_a_task_started_by_the_assistant_links_to_its_chat(): void
    {
        $task = Task::factory()->create();
        $conversation = Conversation::factory()->create(['user_id' => $task->server->user_id, 'title' => 'Is the disk full?']);
        $this->startedByAssistant($task, $conversation);

        $this->actingAs($task->server->user)->get("/servers/{$task->server_id}/tasks/{$task->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('assistant.url', "/assistant/{$conversation->id}")
                ->where('assistant.title', 'Is the disk full?'));
    }

    public function test_a_task_from_the_run_command_box_has_no_chat_link(): void
    {
        $task = Task::factory()->create();

        $this->actingAs($task->server->user)->get("/servers/{$task->server_id}/tasks/{$task->id}")
            ->assertInertia(fn (Assert $page) => $page->where('assistant', null));
    }

    public function test_no_link_to_a_chat_i_cannot_open(): void
    {
        // My server's task, but the chat belongs to someone else: no link, and no title leaked.
        $task = Task::factory()->create();
        $this->startedByAssistant($task, Conversation::factory()->create(['title' => 'Someone else’s chat']));

        $this->actingAs($task->server->user)->get("/servers/{$task->server_id}/tasks/{$task->id}")
            ->assertInertia(fn (Assert $page) => $page->where('assistant', null))
            ->assertDontSee('Someone else’s chat');
    }

    public function test_server_page_lists_tasks_without_scripts(): void
    {
        $task = Task::factory()->create(['script' => 'echo SCRIPT_MARKER']);

        $this->actingAs($task->server->user)
            ->get("/servers/{$task->server_id}")
            ->assertInertia(fn (Assert $page) => $page
                ->has('tasks', 1)
                ->where('tasks.0.id', $task->id)
                ->missing('tasks.0.script')
                ->missing('tasks.0.output')
            );
    }

    public function test_output_endpoint_returns_only_the_new_part(): void
    {
        $task = Task::factory()->create();
        $task->appendOutput("hello\nworld\n");
        $url = "/servers/{$task->server_id}/tasks/{$task->id}/output";

        $this->actingAs($task->server->user)->getJson("{$url}?offset=0")
            ->assertJson(['chunk' => "hello\nworld\n", 'offset' => 12, 'has_more' => false]);

        $this->actingAs($task->server->user)->getJson("{$url}?offset=6")
            ->assertJson(['chunk' => "world\n", 'offset' => 12]);

        $this->actingAs($task->server->user)->getJson("{$url}?offset=12")
            ->assertJson(['chunk' => '', 'offset' => 12, 'is_active' => true]);
    }

    public function test_output_offsets_never_split_a_character(): void
    {
        $task = Task::factory()->create();
        $task->appendOutput('aسb'); // "س" is 2 bytes: bytes = a, D8, B3, b
        $url = "/servers/{$task->server_id}/tasks/{$task->id}/output";

        // offset 2 points INSIDE "س": snapped back to 1, so the whole character is returned.
        $this->actingAs($task->server->user)->getJson("{$url}?offset=2")
            ->assertJson(['chunk' => 'سb', 'offset' => 4, 'has_more' => false]);
    }

    public function test_output_endpoint_reads_only_a_slice_not_the_whole_log(): void
    {
        $task = Task::factory()->create();
        $task->appendOutput(str_repeat('x', 100000));
        $url = "/servers/{$task->server_id}/tasks/{$task->id}/output";

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->actingAs($task->server->user)->getJson("{$url}?offset=99990")
            ->assertJson(['chunk' => str_repeat('x', 10), 'offset' => 100000]);

        $taskQueries = array_filter($queries, fn ($sql) => str_contains($sql, '"tasks"') || str_contains($sql, ' tasks '));
        $this->assertNotEmpty($taskQueries);
        foreach ($taskQueries as $sql) {
            $this->assertStringNotContainsString('select *', strtolower($sql), "loads the whole row: {$sql}");
            $this->assertStringNotContainsString('"output"', $sql, "selects the output column: {$sql}");
        }
    }

    public function test_a_chunk_cut_by_the_size_limit_never_ends_inside_a_character(): void
    {
        $task = Task::factory()->create();
        $task->appendOutput('a'.str_repeat('س', TaskOutputController::MAX_CHUNK_BYTES)); // the limit lands inside "س"
        $url = "/servers/{$task->server_id}/tasks/{$task->id}/output";

        $first = $this->actingAs($task->server->user)->getJson("{$url}?offset=0")->json();
        $this->assertSame(TaskOutputController::MAX_CHUNK_BYTES - 1, strlen($first['chunk']));
        $this->assertTrue(mb_check_encoding($first['chunk'], 'UTF-8'));

        $second = $this->actingAs($task->server->user)->getJson("{$url}?offset={$first['offset']}")->json();
        $this->assertStringStartsWith('س', $second['chunk']);
    }

    public function test_a_big_log_is_sent_in_pieces(): void
    {
        $task = Task::factory()->create();
        $task->appendOutput(str_repeat("0123456789abcdef\n", 20000)); // 340 KB
        $task->forceFill(['status' => TaskStatus::Finished])->save();
        $url = "/servers/{$task->server_id}/tasks/{$task->id}/output";

        $first = $this->actingAs($task->server->user)->getJson("{$url}?offset=0")->json();
        $this->assertSame(TaskOutputController::MAX_CHUNK_BYTES, strlen($first['chunk']));
        $this->assertTrue($first['has_more']);

        $second = $this->actingAs($task->server->user)->getJson("{$url}?offset={$first['offset']}")->json();
        $this->assertFalse($second['has_more']);
        $this->assertSame(340000, strlen($first['chunk'].$second['chunk']));
    }
}
