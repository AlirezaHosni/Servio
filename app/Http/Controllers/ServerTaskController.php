<?php

namespace App\Http\Controllers;

use App\Http\Requests\RunCommandRequest;
use App\Http\Resources\TaskResource;
use App\Models\Server;
use App\Models\Task;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ServerTaskController extends Controller
{
    /** POST /servers/{server}/tasks: the "Run command" box. */
    public function store(RunCommandRequest $request, Server $server, TaskRunner $runner): RedirectResponse
    {
        $command = $request->validated('command');

        // A readable name for the task list: the first line, shortened.
        $name = 'Run: '.Str::limit(strtok(trim($command), "\n"), 60);

        $task = $runner->run($server, $name, $command, $request->user());

        return to_route('servers.tasks.show', [$server, $task]);
    }

    /** GET /servers/{server}/tasks/{task}: the task page (the log is loaded by the page itself). */
    public function show(Server $server, Task $task): Response
    {
        Gate::authorize('view', $server);

        $task->load(['user', 'toolCall.conversation:id,user_id,title']);

        return Inertia::render('Tasks/Show', [
            'server' => $server->only('id', 'name'),
            'task' => [
                ...TaskResource::make($task)->resolve(),
                'script' => $task->script, // only here, for the server's owner
            ],
            'assistant' => $this->assistantLink($task),
        ]);
    }

    /**
     * "Started by the assistant in <chat>", when Claude asked for this task.
     *
     * Checked with the conversation's own policy, not just the server's: seeing a server's
     * tasks must not hand out links (or titles) of chats you can't open. Today the owners
     * are the same person; this keeps it right if servers are ever shared.
     *
     * @return array{url: string, title: string}|null
     */
    private function assistantLink(Task $task): ?array
    {
        $conversation = $task->toolCall?->conversation;

        if (! $conversation || Gate::denies('view', $conversation)) {
            return null;
        }

        return [
            'url' => "/assistant/{$conversation->id}",
            'title' => $conversation->title ?: 'New conversation',
        ];
    }
}
