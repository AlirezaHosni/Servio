<?php

namespace App\Http\Controllers;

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
 * HTTPS for a site (step 4, part D):
 *   POST /servers/{server}/sites/{site}/certificate   issue (or re-issue) a Let's Encrypt certificate
 *
 * Inside scopeBindings (routes/web.php): the site must belong to the server.
 * The work is ServerActions::issueCertificate(), shared with the issue_certificate tool.
 */
class SiteCertificateController extends Controller
{
    public function __construct(private readonly ServerActions $actions, private readonly TaskRunner $runner) {}

    public function store(Request $request, Server $server, Site $site): RedirectResponse
    {
        Gate::authorize('update', $server);

        try {
            $task = $this->actions->issueCertificate($site, $request->user());
        } catch (ActionRefused $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        }

        $this->runner->start($task);

        return to_route('servers.tasks.show', [$server, $task]);
    }
}
