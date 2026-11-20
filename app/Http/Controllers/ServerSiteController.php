<?php

namespace App\Http\Controllers;

use App\Enums\ProvisionStatus;
use App\Enums\SiteStatus;
use App\Http\Requests\StoreSiteRequest;
use App\Http\Resources\SiteResource;
use App\Models\Server;
use App\Models\Site;
use App\Recipes\CreateSite;
use App\Models\Deployment;
use App\Recipes\DeleteSite;
use App\Recipes\DeploySite;
use App\Recipes\Recipe;
use App\Services\Tasks\TaskRunner;
use App\Models\Task;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
 * Every action that starts a task follows the same order as provisioning:
 * claim the row (status), create + link the task, commit, then start it.
 */
class ServerSiteController extends Controller
{
    public function __construct(private readonly TaskRunner $runner) {}

    public function store(StoreSiteRequest $request, Server $server): RedirectResponse
    {
        if ($server->provision_status !== ProvisionStatus::Provisioned) {
            Inertia::flash('error', 'Provision this server first: sites need nginx and PHP.');

            return back();
        }

        try {
            $site = DB::transaction(function () use ($request, $server) {
                $site = new Site($request->validated());
                $site->server()->associate($server);
                $site->php_version = $server->php_version;
                $site->save();

                $this->linkTask($site, new CreateSite($site), $request);

                return $site;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Check-then-act race (TOCTOU): validation's SELECT said "free", then another
            // request inserted the same domain before our INSERT, and the unique index stopped
            // us. That's the expected case, but CHECK it instead of assuming it: any other
            // unique index failing here is a real bug, and must not be shown as "duplicate".
            // (The transaction rolled back, so this query sees the other request's row.)
            if (! $server->sites()->where('domain', $request->validated('domain'))->exists()) {
                throw $e;
            }

            Inertia::flash('error', 'This server already has a site with this domain.');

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

        return $this->claimAndRun($request, $server, $site, from: [SiteStatus::Active, SiteStatus::Failed],
            to: SiteStatus::Creating, recipe: new CreateSite($site));
    }

    public function destroy(Request $request, Server $server, Site $site): RedirectResponse
    {
        Gate::authorize('update', $server);

        // Typed confirmation, checked HERE too: a crafted request can't skip the UI's input.
        if ($request->input('confirm_domain') !== $site->domain) {
            Inertia::flash('error', 'Type the domain exactly to confirm deleting the site.');

            return back();
        }

        return $this->claimAndRun($request, $server, $site, from: [SiteStatus::Active, SiteStatus::Failed],
            to: SiteStatus::Deleting, recipe: new DeleteSite($site));
    }

    /**
     * Move the site from one of $from to $to with a conditional UPDATE (so two clicks or
     * two tabs can't start two tasks), link the new task, and start it after the commit.
     *
     * @param  list<SiteStatus>  $from
     */
    private function claimAndRun(Request $request, Server $server, Site $site, array $from, SiteStatus $to, Recipe $recipe): RedirectResponse
    {
        $task = DB::transaction(function () use ($request, $site, $from, $to, $recipe) {
            $claimed = Site::whereKey($site->id)
                ->whereIn('status', array_map(fn (SiteStatus $status) => $status->value, $from))
                ->update(['status' => $to->value]);

            return $claimed === 1 ? $this->linkTask($site, $recipe, $request) : null;
        });

        if ($task === null) {
            Inertia::flash('error', 'A task is already running for this site. Wait for it to finish.');

            return back();
        }

        $this->runner->start($task);

        return to_route('servers.tasks.show', [$server, $task]);
    }

    private function linkTask(Site $site, Recipe $recipe, Request $request): Task
    {
        $task = $this->runner->createFromRecipe($site->server, $recipe, $request->user());
        $site->forceFill(['task_id' => $task->id])->save();
        $site->setRelation('task', $task);

        return $task;
    }
}
