<?php

namespace App\Services\Tasks;

use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Recipes\Recipe;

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
        return $this->start($this->create($server, $name, $script, $user, $timeout));
    }

    /**
     * Record the task WITHOUT queueing it yet.
     *
     * For callers that must link something to the task before it can possibly run: the
     * assistant saves "tool call #5 → task #12" first, then start()s it. Otherwise a fast
     * command could finish before the link exists, and nobody would know whom to tell.
     */
    public function create(Server $server, string $name, string $script, ?User $user = null, int $timeout = 600): Task
    {
        $task = new Task([
            'name' => $name,
            'script' => $script,
            'timeout' => max(1, min($timeout, self::MAX_TIMEOUT)),
        ]);
        $task->server()->associate($server);
        $task->user()->associate($user);
        $task->save();

        return $task;
    }

    /** Run a recipe: its name, script and timeout become the task. */
    public function runRecipe(Server $server, Recipe $recipe, ?User $user = null): Task
    {
        return $this->start($this->createFromRecipe($server, $recipe, $user));
    }

    /** create() for a recipe: record it, link it, THEN start() it. */
    public function createFromRecipe(Server $server, Recipe $recipe, ?User $user = null): Task
    {
        return $this->create($server, $recipe->name(), $recipe->script(), $user, $recipe->timeout());
    }

    public function start(Task $task): Task
    {
        RunTask::dispatch($task);

        return $task;
    }
}
