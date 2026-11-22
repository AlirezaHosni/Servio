<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSiteRepositoryRequest;
use App\Models\Server;
use App\Models\Site;
use App\Services\Actions\ActionRefused;
use App\Services\Actions\ServerActions;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Deploying a site (step 4, part C):
 *   PUT  /servers/{server}/sites/{site}/repository   save repository, branch, deploy script
 *   POST /servers/{server}/sites/{site}/deployments  deploy now
 *
 * Inside scopeBindings (routes/web.php): the site must belong to the server.
 */
class SiteDeploymentController extends Controller
{
    public function __construct(private readonly ServerActions $actions, private readonly TaskRunner $runner) {}

    /** Only settings: nothing runs on the server. Takes effect on the next deploy. */
    public function updateRepository(UpdateSiteRepositoryRequest $request, Server $server, Site $site): RedirectResponse
    {
        $site->forceFill($request->validated())->save();
        Inertia::flash('success', 'Deploy settings saved. They are used from the next deploy.');

        return back();
    }

    public function store(Request $request, Server $server, Site $site): RedirectResponse
    {
        Gate::authorize('update', $server);

        // Checks, claim (active → deploying), deployment row and task: ServerActions, shared
        // with the assistant's deploy_site tool.
        try {
            $task = $this->actions->deploySite($site, $request->user());
        } catch (ActionRefused $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        $this->runner->start($task);

        return to_route('servers.tasks.show', [$server, $task]);
    }
}
