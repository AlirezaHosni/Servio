<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSiteRequest;
use App\Http\Resources\SiteResource;
use App\Models\Server;
use App\Models\Site;
use App\Recipes\CreateSite;
use App\Models\Deployment;
use App\Recipes\DeploySite;
use App\Services\Actions\ActionRefused;
use App\Services\Actions\ServerActions;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sites on a server:
 *   POST   /servers/{server}/sites                 create (runs CreateSite)
 *   GET    /servers/{server}/sites/{site}          the site page
 *   POST   /servers/{server}/sites/{site}/install  run CreateSite again (after a failure)
 *   DELETE /servers/{server}/sites/{site}          delete (runs DeleteSite; typed confirmation)
 *
 * Who may: the server's owner (ServerPolicy). Which site: scopeBindings in routes/web.php,
 * so /servers/1/sites/9 is a 404 unless site 9 is on server 1.
 *
 * The checks, claims and tasks live in ServerActions (shared with the assistant's tools):
 * claim the row (status), create + link the task, commit; here we only start it.
 */
class ServerSiteController extends Controller
{
    public function __construct(private readonly ServerActions $actions, private readonly TaskRunner $runner) {}

    public function store(StoreSiteRequest $request, Server $server): RedirectResponse
    {
        try {
            $site = $this->actions->createSite($server, $request->validated('domain'), $request->validated('web_directory'), $request->user());
        } catch (ActionRefused $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        $this->runner->start($site->task);

        return to_route('servers.sites.show', [$server, $site]);
    }

    public function show(Server $server, Site $site): Response
    {
        Gate::authorize('view', $server);

        return Inertia::render('Sites/Show', [
            'server' => $server->only('id', 'name', 'ip_address'),
            'site' => SiteResource::make($site->load('task'))->resolve(),
            // Exactly what Servio writes to /etc/nginx/sites-available/<domain>.
            'nginxConfig' => (new CreateSite($site))->nginxConfig(),
            // The script the next deploy runs (the site's own, or the default).
            'deployScript' => $site->deploy_script ?? DeploySite::DEFAULT_SCRIPT,
            'defaultDeployScript' => DeploySite::DEFAULT_SCRIPT,
            'deployments' => fn () => $site->deployments()->with('user:id,name')->limit(10)->get()
                ->map(fn (Deployment $deployment) => [
                    'id' => $deployment->id,
                    'branch' => $deployment->branch,
                    'commit' => $deployment->commit,
                    'status' => $deployment->status->value,
                    'by' => $deployment->user?->name,
                    'task_id' => $deployment->task_id,
                    'created_at' => $deployment->created_at->diffForHumans(),
                ]),
        ]);
    }

    /** Run CreateSite again: after a failure, or to rewrite the nginx config. Safe to repeat. */
    public function install(Request $request, Server $server, Site $site): RedirectResponse
    {
        Gate::authorize('update', $server);

        return $this->run($server, fn () => $this->actions->reinstallSite($site, $request->user()));
    }

    public function destroy(Request $request, Server $server, Site $site): RedirectResponse
    {
        Gate::authorize('update', $server);

        // Typed confirmation, checked HERE too: a crafted request can't skip the UI's input.
        if ($request->input('confirm_domain') !== $site->domain) {
            Inertia::flash('error', 'Type the domain exactly to confirm deleting the site.');

            return back();
        }

        return $this->run($server, fn () => $this->actions->deleteSite($site, $request->user()));
    }

    /** Create the task (ServerActions claims the site), start it, open its live log. */
    private function run(Server $server, \Closure $action): RedirectResponse
    {
        try {
            $task = $action();
        } catch (ActionRefused $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        $this->runner->start($task);

        return to_route('servers.tasks.show', [$server, $task]);
    }
}
