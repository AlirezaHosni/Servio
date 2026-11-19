<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Models\Task;
use App\Services\Ssh\CommandTimedOutException;
use App\Services\Ssh\RemoteScript;
use App\Services\Ssh\ServerConnector;
use App\Services\Ssh\SshException;
use App\Services\Tasks\OutputBuffer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Tries;
use Throwable;

/**
 * Runs one Task: connect (verified host key) → stream the script's output into the DB
 * while it runs → record how it ended.
 *
 * Every later feature (sites, deploys, SSL, cron…) is "build a script, run it as a task".
 */
#[Tries(1)] // NEVER retry automatically: re-running a half-finished deploy is dangerous
#[FailOnTimeout]
#[DeleteWhenMissingModels]
class RunTask implements ShouldQueue
{
    use Queueable;

    /**
     * When the WORKER kills the job. A plain property (not the #[Timeout] attribute)
     * because it depends on the task: its own timeout + room to connect (2 attempts ≈ 100s).
     * It's computed at dispatch and stored in the job payload.
     */
    public $timeout;

    public function __construct(public Task $task)
    {
        $this->timeout = $task->timeout + 120;
    }

    public function handle(ServerConnector $connector): void
    {
        $task = $this->task;

        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();

        try {
            $ssh = $connector->connect($task->server);
        } catch (SshException $e) {
            $this->finish(TaskStatus::Failed, note: "Could not connect: {$e->getMessage()}");

            return;
        }

        $buffer = new OutputBuffer($task);

        try {
            $exitCode = $ssh->stream(
                RemoteScript::command($task->script),
                $task->timeout,
                fn (string $chunk) => $buffer->add($chunk),
            );
            $buffer->flush();

            $this->finish($exitCode === 0 ? TaskStatus::Finished : TaskStatus::Failed, $exitCode);
        } catch (CommandTimedOutException $e) {
            $buffer->flush();
            $this->finish(TaskStatus::TimedOut, note: $e->getMessage());
        } catch (SshException $e) {
            $buffer->flush();
            $this->finish(TaskStatus::Failed, note: $e->getMessage());
        } finally {
            $ssh->disconnect();
        }
    }

    /** The job crashed or the worker killed it: never leave a task "running" forever. */
    public function failed(?Throwable $e): void
    {
        if ($this->task->fresh()?->status->isActive()) {
            $this->finish(TaskStatus::Failed, note: $e?->getMessage() ?: 'The task crashed or was killed.');
        }
    }

    private function finish(TaskStatus $status, ?int $exitCode = null, ?string $note = null): void
    {
        if ($note !== null) {
            // Servio's own messages are prefixed, so they're never confused with server output.
            $this->task->appendOutput("\n[servio] {$note}\n");
        }

        $this->task->forceFill([
            'status' => $status,
            'exit_code' => $exitCode,
            'finished_at' => now(),
        ])->save();

        // Announce it AFTER the final status is saved: listeners read the finished task.
        TaskFinished::dispatch($this->task);
    }
}
