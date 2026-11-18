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

        return Inertia::render('Tasks/Show', [
            'server' => $server->only('id', 'name'),
            'task' => [
                ...TaskResource::make($task->load('user'))->resolve(),
                'script' => $task->script, // only here, for the server's owner
            ],
        ]);
    }
}
