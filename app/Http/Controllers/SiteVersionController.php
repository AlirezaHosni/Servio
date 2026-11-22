<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Site;
use App\Services\Actions\ActionRefused;
use App\Services\Sites\SiteVersions;
use App\Services\Ssh\SshException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * POST /servers/{server}/sites/{site}/versions: read the site's Laravel and PHP versions from
 * the server now (Extra 1). A POST, not a GET: it connects to the server and stores the result.
 */
class SiteVersionController extends Controller
{
    public function store(Server $server, Site $site, SiteVersions $versions): RedirectResponse
    {
        Gate::authorize('view', $server);

        try {
            $found = $versions->check($site);
        } catch (ActionRefused $e) {
            Inertia::flash('error', $e->getMessage());

            return back();
        } catch (SshException $e) {
            Inertia::flash('error', "Couldn't read the versions: {$e->getMessage()}");

            return back();
        }

        Inertia::flash($found['found_lock'] ? 'success' : 'error', $found['found_lock']
            ? 'Versions updated.'
            : 'No composer.lock in the site folder yet: deploy the site first (or it isn\'t a Composer project).');

        return back();
    }
}
