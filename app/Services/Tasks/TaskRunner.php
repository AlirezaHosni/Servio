<?php

namespace App\Services\Tasks;

use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;

/**
 * The ONE entry point for running something on a server:
 *
 *     app(TaskRunner::class)->run($server, 'Deploy example.com', $script, $user);
 *
 * It records the task (what, where, who) and queues it. Controllers never dispatch
 * RunTask themselves, so every run is recorded the same way.
 */
final class TaskRunner
{
    /** Hard upper limit for any task. Must stay below the queue's retry_after (see config/queue.php). */
    public const MAX_TIMEOUT = 3600;

    public function run(Server $server, string $name, string $script, ?User $user = null, int $timeout = 600): Task
    {
        $task = new Task([
            'name' => $name,
            'script' => $script,
            'timeout' => max(1, min($timeout, self::MAX_TIMEOUT)),
        ]);
        $task->server()->associate($server);
        $task->user()->associate($user);
        $task->save();

        RunTask::dispatch($task);

        return $task;
    }
}
