<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\Http\Requests\UpdateSiteRepositoryRequest;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Recipes\DeploySite;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
    public function __construct(private readonly TaskRunner $runner) {}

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

        // Explain what's missing instead of failing on the server.
        $missing = match (true) {
            $site->repository === null => 'Connect a repository first.',
            $site->deploy_key === null => 'This site has no deploy key yet: run its setup again to create one.',
            default => null,
        };
        if ($missing !== null) {
            Inertia::flash('error', $missing);

            return back();
        }

        $recipe = new DeploySite($site, $site->deploy_script ?? DeploySite::DEFAULT_SCRIPT);

        // Claim (active → deploying), record the deployment, link the task, commit, start.
        // The same order as every other task: see "Atomic Claims" and "Link Before You Start".
        $deployment = DB::transaction(function () use ($request, $site, $recipe) {
            $claimed = Site::whereKey($site->id)
                ->where('status', SiteStatus::Active->value)
                ->update(['status' => SiteStatus::Deploying->value]);

            if ($claimed === 0) {
                return null;
            }

            $task = $this->runner->createFromRecipe($site->server, $recipe, $request->user());
            $site->forceFill(['task_id' => $task->id])->save();

            $deployment = new Deployment;
            $deployment->forceFill(['branch' => $site->branch, 'status' => 'running']);
            $deployment->site()->associate($site);
            $deployment->task()->associate($task);
            $deployment->user()->associate($request->user());
            $deployment->save();

            return $deployment;
        });

        if ($deployment === null) {
            Inertia::flash('error', $site->status === SiteStatus::Active
                ? 'A task is already running for this site. Wait for it to finish.'
                : 'Only an active site can be deployed. Wait for the running task, or run the setup again.');

            return back();
        }

        $this->runner->start($deployment->task);

        return to_route('servers.tasks.show', [$server, $deployment->task]);
    }
}
