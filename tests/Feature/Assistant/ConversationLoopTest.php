<?php

namespace Tests\Feature\Assistant;

use App\Enums\ConversationStatus;
use App\Enums\ToolCallStatus;
use App\Models\Conversation;
use App\Models\Server;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\Assistant\AssistantPrompt;
use App\Services\Assistant\ConversationBusyException;
use App\Services\Assistant\ConversationLoop;
use App\Services\Assistant\ToolApprovals;
use App\Services\Assistant\Tools\TaskSummary;
use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeGateway;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Tasks\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeClaudeGateway;
use Tests\Fakes\FakeSshConnection;
use Tests\Fakes\FakeSshConnectionFactory;
use Tests\TestCase;

/**
 * The whole engine with a scripted Claude and a fake SSH server. The queue is "sync" in tests,
 * so approve → RunTask → TaskFinished → resume → Claude all happen inside one call.
 */
class ConversationLoopTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Server $server;

    private FakeSshConnection $ssh;

    private FakeClaudeGateway $claude;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        $this->user = User::factory()->create();
        $this->server = Server::factory()->pinned('SHA256:fake-host-key')->create(['user_id' => $this->user->id, 'name' => 'test', 'ip_address' => '203.0.113.7']);

        $this->ssh = new FakeSshConnection;
        $this->app->instance(SshConnectionFactory::class, new FakeSshConnectionFactory($this->ssh));

        $this->claude = new FakeClaudeGateway;
        $this->app->instance(ClaudeGateway::class, $this->claude);
    }

    private function conversation(): Conversation
    {
        return Conversation::factory()->create(['user_id' => $this->user->id, 'title' => null]);
    }

    private function send(Conversation $conversation, string $text): Conversation
    {
        app(ConversationLoop::class)->sendUserMessage($conversation, $text);

        return $conversation->refresh();
    }

    private function runCommand(string $script = 'df -h /', ?int $serverId = null, string $id = 'toolu_run1'): array
    {
        return ['run_command', ['server_id' => $serverId ?? $this->server->id, 'script' => $script, 'reason' => 'Check free disk space'], $id];
    }

    /** The last message of the N-th request Claude received (0-based). */
    private function lastMessageOfRequest(int $index): array
    {
        $messages = $this->claude->requests[$index]->messages;

        return end($messages);
    }

    public function test_a_plain_answer_ends_idle(): void
    {
        $this->claude->replyText('Hello! How can I help?');

        $conversation = $this->send($this->conversation(), "Hi there\nsecond line");

        $this->assertSame(ConversationStatus::Idle, $conversation->status);
        $this->assertSame('Hi there', $conversation->title);
        $this->assertCount(2, $conversation->messages);
        $this->assertSame(AssistantPrompt::SYSTEM, $this->claude->requests[0]->system);
        $this->assertSame(['list_servers', 'get_task_output', 'run_command', 'list_sites', 'get_site_versions', 'provision_server', 'create_site', 'deploy_site', 'issue_certificate', 'delete_site'], array_column($this->claude->requests[0]->tools, 'name'));
        $this->assertSame(120, $conversation->input_tokens + $conversation->output_tokens);
    }

    public function test_a_free_tool_runs_immediately_and_the_loop_continues(): void
    {
        $this->claude->replyToolUse('list_servers', [], 'toolu_ls')->replyText('You have one server: test.');

        $conversation = $this->send($this->conversation(), 'Which servers do I have?');

        $this->assertSame(ConversationStatus::Idle, $conversation->status);
        $call = ToolCall::sole();
        $this->assertSame(ToolCallStatus::Completed, $call->status);
        $this->assertStringContainsString('"name": "test"', $call->result);
        $this->assertStringNotContainsString('203.0.113.7', $call->result, 'the IP address is not sent to Claude');

        // The 2nd request ends with the tool result, answering the right tool_use id.
        $this->assertSame(['role' => 'user', 'content' => [[
            'type' => 'tool_result', 'tool_use_id' => 'toolu_ls', 'content' => $call->result, 'is_error' => false,
        ]]], $this->lastMessageOfRequest(1));
    }

    public function test_run_command_waits_for_a_human_and_runs_nothing(): void
    {
        $this->claude->replyToolUse(...$this->runCommand());

        $conversation = $this->send($this->conversation(), 'Is the disk full?');

        $this->assertSame(ConversationStatus::AwaitingApproval, $conversation->status);
        $this->assertSame(ToolCallStatus::PendingApproval, ToolCall::sole()->status);
        $this->assertSame(0, Task::count());
        $this->assertSame([], $this->ssh->commands);
        $this->assertCount(1, $this->claude->requests);
    }

    public function test_approving_runs_the_task_and_resumes_with_its_result(): void
    {
        $this->ssh->streamChunks = ["Filesystem  Size  Used Avail Use%\n/dev/sda1   40G   32G  8G   81%\n"];
        $this->claude->replyToolUse(...$this->runCommand())->replyText('Your disk is 81% full.');
        $conversation = $this->send($this->conversation(), 'Is the disk full?');

        $this->assertTrue(app(ToolApprovals::class)->approve(ToolCall::sole(), $this->user));

        $call = ToolCall::sole();
        $this->assertSame(ToolCallStatus::Completed, $call->status);
        $this->assertSame($this->user->id, $call->decided_by);
        $this->assertNotNull($call->decided_at);
        $this->assertSame(["df -h /\n"], $this->ssh->decodedScripts(), 'exactly the approved script ran (RemoteScript adds the final newline)');
        $this->assertSame('AI: df -h /', $call->task->name);
        $this->assertSame($this->user->id, $call->task->user_id);

        $result = $this->lastMessageOfRequest(1)['content'][0];
        $this->assertSame('toolu_run1', $result['tool_use_id']);
        $this->assertStringContainsString('exit code 0', $result['content']);
        $this->assertStringContainsString("<output>\nFilesystem", $result['content']);
        $this->assertFalse($result['is_error']);

        $this->assertSame(ConversationStatus::Idle, $conversation->refresh()->status);
    }

    public function test_a_failing_command_is_a_result_not_a_tool_error(): void
    {
        $this->ssh->streamChunks = ["ls: cannot access '/nope': No such file or directory\n"];
        $this->ssh->streamExitCode = 2;
        $this->claude->replyToolUse(...$this->runCommand('ls /nope'))->replyText('That folder does not exist.');
        $this->send($this->conversation(), 'Is /nope there?');

        app(ToolApprovals::class)->approve(ToolCall::sole(), $this->user);

        $result = $this->lastMessageOfRequest(1)['content'][0];
        $this->assertStringContainsString('exit code 2', $result['content']);
        $this->assertFalse($result['is_error'], 'the tool worked; the command just failed');
    }

    public function test_rejecting_tells_claude_why_and_runs_nothing(): void
    {
        $this->claude->replyToolUse(...$this->runCommand('rm -rf /var/log/*'))->replyText('OK, I will not delete the logs.');
        $conversation = $this->send($this->conversation(), 'Free some space');

        $this->assertTrue(app(ToolApprovals::class)->reject(ToolCall::sole(), $this->user, 'Never delete logs'));

        $call = ToolCall::sole();
        $this->assertSame(ToolCallStatus::Rejected, $call->status);
        $this->assertSame('Never delete logs', $call->decision_note);
        $this->assertSame(0, Task::count());

        $result = $this->lastMessageOfRequest(1)['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('rejected', $result['content']);
        $this->assertStringContainsString('Never delete logs', $result['content']);
        $this->assertSame(ConversationStatus::Idle, $conversation->refresh()->status);
    }

    public function test_another_users_server_is_refused_without_asking_anyone(): void
    {
        $someoneElses = Server::factory()->create();
        $this->claude->replyToolUse(...$this->runCommand(serverId: $someoneElses->id))->replyText('I cannot access that server.');

        $conversation = $this->send($this->conversation(), 'Check server '.$someoneElses->id);

        $call = ToolCall::sole();
        $this->assertSame(ToolCallStatus::Failed, $call->status);
        $this->assertStringContainsString('No server with id', $call->result);
        $this->assertSame(0, Task::count());
        $this->assertSame(ConversationStatus::Idle, $conversation->status, 'no approval was asked for');
    }

    public function test_approving_twice_runs_the_command_once(): void
    {
        $this->claude->replyToolUse(...$this->runCommand())->replyText('Done.');
        $this->send($this->conversation(), 'Is the disk full?');
        $call = ToolCall::sole();

        $first = app(ToolApprovals::class)->approve($call, $this->user);
        $second = app(ToolApprovals::class)->approve($call, $this->user);       // double click / second teammate
        $reject = app(ToolApprovals::class)->reject($call, $this->user);        // too late

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertFalse($reject);
        $this->assertSame(1, Task::count());
        $this->assertCount(1, $this->ssh->decodedScripts());
    }

    public function test_two_tools_in_one_reply_are_answered_together(): void
    {
        $this->claude
            ->reply([
                ['type' => 'tool_use', 'id' => 'toolu_a', 'name' => 'list_servers', 'input' => []],
                ['type' => 'tool_use', 'id' => 'toolu_b', 'name' => 'run_command', 'input' => $this->runCommand()[1]],
            ], 'tool_use')
            ->replyText('All checked.');
        $conversation = $this->send($this->conversation(), 'Check everything');

        // list_servers already ran, but nothing goes back until run_command is decided too.
        $this->assertSame(ConversationStatus::AwaitingApproval, $conversation->status);
        $this->assertCount(2, $conversation->messages);

        app(ToolApprovals::class)->approve(ToolCall::where('tool_use_id', 'toolu_b')->sole(), $this->user);

        $results = $this->lastMessageOfRequest(1)['content'];
        $this->assertSame(['toolu_a', 'toolu_b'], array_column($results, 'tool_use_id'), 'one message, both results, in order');
    }

    public function test_the_round_limit_stops_a_looping_model(): void
    {
        config(['services.anthropic.max_tool_rounds' => 2]);
        $this->claude->replyToolUse('list_servers', [], 'toolu_1')->replyToolUse('list_servers', [], 'toolu_2')->replyToolUse('list_servers', [], 'toolu_3');

        $conversation = $this->send($this->conversation(), 'Loop forever');

        $this->assertSame(ConversationStatus::Failed, $conversation->status);
        $this->assertStringContainsString('2 tool rounds', $conversation->last_error);
        $this->assertCount(2, $this->claude->requests);
    }

    public function test_sending_while_waiting_for_approval_is_refused(): void
    {
        $this->claude->replyToolUse(...$this->runCommand());
        $conversation = $this->send($this->conversation(), 'Is the disk full?');

        $this->expectException(ConversationBusyException::class);
        $this->send($conversation, 'Hello?');
    }

    public function test_a_claude_error_fails_the_conversation_and_the_user_can_try_again(): void
    {
        $this->claude->fail(new ClaudeException('Claude is overloaded or had an error. Try again shortly.', retryable: true))
            ->replyText('Hi again.');

        $conversation = $this->send($this->conversation(), 'Hi');
        $this->assertSame(ConversationStatus::Failed, $conversation->status);
        $this->assertStringContainsString('overloaded', $conversation->last_error);

        $conversation = $this->send($conversation, 'Hi, again');
        $this->assertSame(ConversationStatus::Idle, $conversation->status);
        $this->assertNull($conversation->last_error);
    }

    public function test_a_cut_off_tool_call_is_never_run_and_history_stays_valid(): void
    {
        $this->claude->reply([['type' => 'tool_use', 'id' => 'toolu_cut', 'name' => 'run_command', 'input' => ['server_id' => $this->server->id]]], 'max_tokens')
            ->replyText('Sorry, let me try again.');

        $conversation = $this->send($this->conversation(), 'Check the disk');

        $this->assertSame(ConversationStatus::Failed, $conversation->status);
        $this->assertSame(ToolCallStatus::Failed, ToolCall::sole()->status);
        $this->assertSame(0, Task::count());

        // The tool_use still got its tool_result, so the next request is valid.
        $this->send($conversation, 'Try again');
        $history = $this->claude->requests[1]->messages;
        $this->assertSame('toolu_cut', $history[2]['content'][0]['tool_use_id']);
    }

    public function test_unknown_tools_and_bad_input_are_reported_back_to_claude(): void
    {
        $this->claude
            ->reply([
                ['type' => 'tool_use', 'id' => 'toolu_x', 'name' => 'format_disk', 'input' => []],
                ['type' => 'tool_use', 'id' => 'toolu_y', 'name' => 'run_command', 'input' => ['server_id' => 'abc', 'script' => 'ls']],
            ], 'tool_use')
            ->replyText('Sorry.');

        $this->send($this->conversation(), 'Do something');

        $results = collect($this->lastMessageOfRequest(1)['content'])->keyBy('tool_use_id');
        $this->assertStringContainsString('Unknown tool', $results['toolu_x']['content']);
        $this->assertStringContainsString('Invalid input', $results['toolu_y']['content']);
        $this->assertTrue($results['toolu_y']['is_error']);
    }

    public function test_get_task_output_reads_only_the_users_own_tasks(): void
    {
        $mine = Task::factory()->create(['server_id' => $this->server->id]);
        $mine->appendOutput("hello from my task\n");
        $notMine = Task::factory()->create();
        $this->claude
            ->reply([
                ['type' => 'tool_use', 'id' => 'toolu_m', 'name' => 'get_task_output', 'input' => ['task_id' => $mine->id]],
                ['type' => 'tool_use', 'id' => 'toolu_n', 'name' => 'get_task_output', 'input' => ['task_id' => $notMine->id]],
            ], 'tool_use')
            ->replyText('Done.');

        $this->send($this->conversation(), 'Show the tasks');

        $results = collect($this->lastMessageOfRequest(1)['content'])->keyBy('tool_use_id');
        $this->assertStringContainsString('hello from my task', $results['toolu_m']['content']);
        $this->assertStringContainsString('No task with id', $results['toolu_n']['content']);
    }

    public function test_tasks_from_the_run_command_form_are_ignored(): void
    {
        $this->ssh->streamChunks = ["ok\n"];

        app(TaskRunner::class)->run($this->server, 'Manual', 'echo ok', $this->user);

        $this->assertSame(0, ToolCall::count());
        $this->assertSame([], $this->claude->requests);
    }

    public function test_only_the_end_of_a_long_output_is_sent(): void
    {
        $task = Task::factory()->create(['server_id' => $this->server->id]);
        $task->appendOutput(str_repeat("noise line\n", 5000)."THE ERROR IS HERE\n");

        $summary = TaskSummary::for($task->refresh());

        $this->assertLessThan(11 * 1024, strlen($summary));
        $this->assertStringContainsString('THE ERROR IS HERE', $summary);
        $this->assertStringContainsString('earlier output omitted', $summary);
    }
}
