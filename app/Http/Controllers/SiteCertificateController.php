<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\Models\Server;
use App\Models\Site;
use App\Recipes\IssueCertificate;
use App\Services\Tasks\TaskRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * HTTPS for a site (step 4, part D):
 *   POST /servers/{server}/sites/{site}/certificate   issue (or re-issue) a Let's Encrypt certificate
 *
 * Inside scopeBindings (routes/web.php): the site must belong to the server.
 */
class SiteCertificateController extends Controller
{
    public function __construct(private readonly TaskRunner $runner) {}

    public function store(Request $request, Server $server, Site $site): RedirectResponse
    {
        Gate::authorize('update', $server);

        // Explain it here instead of failing on the server (or at Let's Encrypt).
        if (! IssueCertificate::isPublicDomain($site->domain)) {
            Inertia::flash('error', "Let's Encrypt only issues certificates for public domains. {$site->domain} is a test or local name.");

            return back();
        }

        $recipe = new IssueCertificate($site);

        // Claim (active → securing), link the task, commit, then start: the same order as
        // every other task, so two clicks can't start two certbot runs.
        $task = DB::transaction(function () use ($request, $site, $recipe) {
            $claimed = Site::whereKey($site->id)
                ->where('status', SiteStatus::Active->value)
                ->update(['status' => SiteStatus::Securing->value]);

            if ($claimed === 0) {
                return null;
            }

            $task = $this->runner->createFromRecipe($site->server, $recipe, $request->user());
            $site->forceFill(['task_id' => $task->id])->save();

            return $task;
        });

        if ($task === null) {
            Inertia::flash('error', $site->status->isBusy()
                ? 'A task is already running for this site. Wait for it to finish.'
                : 'Only an active site can get a certificate. Run the setup again first.');

            return back();
        }

        $this->runner->start($task);

        return to_route('servers.tasks.show', [$server, $task]);
    }
}
