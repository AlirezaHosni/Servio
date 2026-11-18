<?php

namespace Tests\Feature\Tasks;

use App\Enums\TaskStatus;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Services\Ssh\HostKey;
use App\Services\Ssh\SshConnectionFactory;
use App\Services\Tasks\OutputBuffer;
use App\Services\Tasks\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeSshConnection;
use Tests\Fakes\FakeSshConnectionFactory;
use Tests\TestCase;

class RunTaskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function fakeServer(FakeSshConnection $ssh = new FakeSshConnection): FakeSshConnection
    {
        $this->app->instance(SshConnectionFactory::class, new FakeSshConnectionFactory($ssh));

        return $ssh;
    }

    public function test_a_successful_script_streams_its_output_and_finishes(): void
    {
        $ssh = $this->fakeServer();
        $ssh->streamChunks = ["Reading package lists...\n", "Done\n"];
        $task = Task::factory()->create(['script' => "apt-get update\n"]);

        RunTask::dispatchSync($task);

        $task->refresh();
        $this->assertSame(TaskStatus::Finished, $task->status);
        $this->assertSame(0, $task->exit_code);
        $this->assertSame("Reading package lists...\nDone\n", $task->output);
        $this->assertNotNull($task->started_at);
        $this->assertNotNull($task->finished_at);
        $this->assertSame(["apt-get update\n"], $ssh->decodedScripts(), 'the exact script reaches the server');
        $this->assertTrue($ssh->disconnected);
    }

    public function test_a_non_zero_exit_code_marks_the_task_failed(): void
    {
        $ssh = $this->fakeServer();
        $ssh->streamChunks = ["E: Unable to locate package nope\n"];
        $ssh->streamExitCode = 100;
        $task = Task::factory()->create();

        RunTask::dispatchSync($task);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame(100, $task->exit_code);
        $this->assertStringContainsString('Unable to locate package', $task->output);
    }

    public function test_a_timeout_keeps_the_output_so_far(): void
    {
        $ssh = $this->fakeServer();
        $ssh->streamChunks = ["step 1 done\n"];
        $ssh->streamTimesOut = true;
        $task = Task::factory()->create(['timeout' => 5]);

        RunTask::dispatchSync($task);

        $task->refresh();
        $this->assertSame(TaskStatus::TimedOut, $task->status);
        $this->assertStringStartsWith("step 1 done\n", $task->output);
        $this->assertStringContainsString('[servio] The command was still running after 5s', $task->output);
    }

    public function test_an_unreachable_server_fails_without_sending_the_script(): void
    {
        $ssh = $this->fakeServer(new FakeSshConnection(reachable: false));
        $task = Task::factory()->create();

        RunTask::dispatchSync($task);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('[servio] Could not connect', $task->output);
        $this->assertSame([], $ssh->commands);
    }

    public function test_a_changed_host_key_stops_the_script_from_being_sent(): void
    {
        $ssh = $this->fakeServer(new FakeSshConnection(new HostKey('ssh-ed25519', 'SHA256:impostor')));
        $server = Server::factory()->pinned('SHA256:real')->create();
        $task = Task::factory()->for($server)->create(['script' => "echo 'DB_PASSWORD=secret' > .env\n"]);

        RunTask::dispatchSync($task);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertStringContainsString('Host key changed', $task->output);
        $this->assertSame([], $ssh->commands, 'secrets in the script must never reach an impostor');
    }

    public function test_the_worker_timeout_follows_the_task_timeout(): void
    {
        $task = Task::factory()->create(['timeout' => 900]);

        $this->assertSame(1020, (new RunTask($task))->timeout); // + 120s to connect
    }

    public function test_the_failed_hook_never_leaves_a_task_running(): void
    {
        $task = Task::factory()->create();
        $task->forceFill(['status' => TaskStatus::Running])->save();

        (new RunTask($task))->failed(new \RuntimeException('Worker was killed'));

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertStringContainsString('[servio] Worker was killed', $task->output);
    }

    public function test_output_is_written_in_batches_not_per_chunk(): void
    {
        $task = Task::factory()->create();
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (str_contains($query->sql, 'SET output =')) {
                $writes++;
            }
        });

        $buffer = new OutputBuffer($task);
        foreach (range(1, 1000) as $i) {
            $buffer->add("line {$i}\n");   // 1000 tiny chunks, arriving within milliseconds
        }
        $buffer->flush();

        $this->assertLessThan(5, $writes, "1000 chunks should take a few writes, not {$writes}");
        $this->assertStringEndsWith("line 1000\n", $task->refresh()->output);
        $this->assertSame(1000, substr_count($task->output, "\n"), 'nothing lost');
    }

    public function test_a_character_split_across_chunks_is_stored_intact(): void
    {
        $task = Task::factory()->create();
        $text = "سلام é 🚀\n";

        $buffer = new OutputBuffer($task);
        foreach (str_split($text, 3) as $piece) {   // 3-byte pieces cut through characters
            $buffer->add($piece);
        }
        $buffer->flush();

        $this->assertSame($text, $task->refresh()->output);
    }

    public function test_complete_utf8_length_finds_the_last_whole_character(): void
    {
        $this->assertSame(3, OutputBuffer::completeUtf8Length('abc'));
        $this->assertSame(1, OutputBuffer::completeUtf8Length("a\xD8"));            // half of "س"
        $this->assertSame(3, OutputBuffer::completeUtf8Length("a\xD8\xB3"));        // "aس" complete
        $this->assertSame(1, OutputBuffer::completeUtf8Length("a\xF0\x9F\x9A"));    // 3 of 🚀's 4 bytes
        $this->assertSame(5, OutputBuffer::completeUtf8Length("a\xF0\x9F\x9A\x80")); // "a🚀" complete
    }

    public function test_invalid_bytes_become_question_marks_instead_of_crashing(): void
    {
        $task = Task::factory()->create();

        $buffer = new OutputBuffer($task);
        $buffer->add("binary: \xFF\xFE ok\n");
        $buffer->flush();

        $this->assertSame("binary: ?? ok\n", $task->refresh()->output);
    }

    public function test_output_up_to_the_limit_is_stored_complete(): void
    {
        $task = Task::factory()->create();
        $lines = array_map(fn ($i) => "line {$i}\n", range(1, 80000)); // ~800 KB: past the head, under the limit

        $buffer = new OutputBuffer($task);
        foreach (array_chunk($lines, 100) as $piece) {
            $buffer->add(implode('', $piece));
        }
        $buffer->flush();

        $output = $task->refresh()->output;
        $this->assertStringContainsString('[servio] Output passed 512 KB', $output); // live log paused…
        $this->assertStringNotContainsString('omitted', $output);                    // …but nothing lost
        $withoutNote = preg_replace('/\n\[servio\] Output passed[^\n]*\n/', '', $output);
        $this->assertSame(implode('', $lines), $withoutNote);
    }

    public function test_runaway_output_keeps_the_start_and_the_end(): void
    {
        $task = Task::factory()->create();

        $buffer = new OutputBuffer($task);
        $buffer->add("== deploy started ==\n");
        for ($i = 0; $i < 50; $i++) {
            $buffer->add(str_repeat("noise\n", 20000)); // 120 KB each, 6 MB in total
        }
        $buffer->add("ERROR: the build failed\n");
        $buffer->flush();

        $output = $task->refresh()->output;
        $this->assertStringStartsWith("== deploy started ==\n", $output);            // the start
        $this->assertStringEndsWith("ERROR: the build failed\n", $output);           // the end: the useful part
        $this->assertMatchesRegularExpression('/\[servio\] … [\d,]+ KB of output omitted/', $output);
        $this->assertLessThan(OutputBuffer::MAX_STORED_BYTES + 500, strlen($output)); // capped
    }

    public function test_characters_stay_intact_at_the_head_and_tail_cuts(): void
    {
        $task = Task::factory()->create();

        $buffer = new OutputBuffer($task);
        for ($i = 0; $i < 400; $i++) {
            // 7-byte pieces of 2-byte characters: the head and tail cuts land inside a character.
            foreach (str_split(str_repeat('س', 2000), 7) as $piece) {
                $buffer->add($piece);
            }
        }
        $buffer->flush();

        $output = $task->refresh()->output;
        $this->assertTrue(mb_check_encoding($output, 'UTF-8'));
        $this->assertStringNotContainsString('?', $output, 'no character was broken and scrubbed');
        $this->assertStringContainsString('omitted', $output);
    }

    public function test_the_task_runner_records_and_queues_the_task(): void
    {
        Queue::fake();
        $server = Server::factory()->create();

        $task = app(TaskRunner::class)->run($server, 'Run command', 'uptime', $server->user, timeout: 99999);

        $this->assertSame(TaskStatus::Pending, $task->status);
        $this->assertTrue($task->user->is($server->user));
        $this->assertSame(TaskRunner::MAX_TIMEOUT, $task->timeout, 'timeout is clamped');
        Queue::assertPushed(RunTask::class, fn ($job) => $job->task->is($task));
    }
}
