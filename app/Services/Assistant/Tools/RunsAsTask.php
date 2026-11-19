<?php

namespace App\Services\Assistant\Tools;

use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;

/**
 * A risky tool: it runs something on a server. Always waits for a human to approve, then
 * runs as a normal Task (queue, streaming, timeouts: everything from step 2).
 */
interface RunsAsTask extends Tool
{
    /** Create (not start) the Task for an approved call. The caller links it, then starts it. */
    public function createTask(ToolCall $call, User $approver): Task;

    /** Turn the finished Task into what Claude will read. */
    public function resultFromTask(Task $task): ToolResult;
}
