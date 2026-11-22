<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProvisionServerRequest;
use App\Models\Server;
use App\Services\Actions\ActionRefused;
use App\Services\Actions\ServerActions;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * POST /servers/{server}/provision: install nginx, PHP, Composer… (the "Provision" button).
 *
 * The checks, the claim and the task live in ServerActions::provision(), shared with the
 * assistant's provision_server tool. Here: who may (ProvisionServerRequest), then start.
 */
class ServerProvisionController extends Controller
{
    public function __invoke(ProvisionServerRequest $request, Server $server, ServerActions $actions, TaskRunner $runner): RedirectResponse
    {
        try {
            $task = $actions->provision($server, $request->validated('php_version'), $request->user());
        } catch (ActionRefused $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        $runner->start($task); // after the commit: the worker must see the link

        return to_route('servers.tasks.show', [$server, $task]);
    }
}
