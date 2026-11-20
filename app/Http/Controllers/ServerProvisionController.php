<?php

namespace App\Http\Controllers;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Http\Requests\ProvisionServerRequest;
use App\Models\Server;
use App\Recipes\ProvisionServer;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * POST /servers/{server}/provision: install nginx, PHP, Composer… (the "Provision" button).
 *
 * The order matters, and it's the same lesson as the assistant's approvals:
 *   1. CLAIM the server atomically (provisioning), so two clicks can't start two runs
 *   2. CREATE the task and LINK it (provision_task_id)
 *   3. only then START it: a fast failure must find the link, or the listener can't tell
 *      which server it belonged to and the server would stay "provisioning" forever
 */
class ServerProvisionController extends Controller
{
    public function __invoke(ProvisionServerRequest $request, Server $server, TaskRunner $runner): RedirectResponse
    {
        // Never tested = host key not pinned yet, and we don't know if SSH works at all.
        if ($server->status !== ServerStatus::Connected) {
            Inertia::flash('error', 'Test the connection first: provisioning needs a working, trusted SSH connection.');

            return back();
        }

        // Wrong or unknown OS: say so now, instead of failing in step 1 on the server.
        if ($reason = ProvisionServer::unsupportedReason($server)) {
            Inertia::flash('error', $reason);

            return back();
        }

        $recipe = new ProvisionServer($server, $request->validated('php_version'));

        $task = DB::transaction(function () use ($server, $recipe, $request, $runner) {
            // Conditional UPDATE: only one request can move it to "provisioning".
            $claimed = Server::whereKey($server->id)
                ->where(fn ($query) => $query
                    ->whereNull('provision_status')
                    ->orWhere('provision_status', '!=', ProvisionStatus::Provisioning->value))
                ->update([
                    'provision_status' => ProvisionStatus::Provisioning->value,
                    'php_version' => $request->validated('php_version'),
                ]);

            if ($claimed === 0) {
                return null;
            }

            $task = $runner->createFromRecipe($server, $recipe, $request->user());
            $server->forceFill(['provision_task_id' => $task->id])->save();

            return $task;
        });

        if ($task === null) {
            Inertia::flash('error', 'This server is already being provisioned.');

            return back();
        }

        $runner->start($task); // after the commit: the worker must see the link

        return to_route('servers.tasks.show', [$server, $task]);
    }
}
