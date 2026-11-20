<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Http\Requests\StoreServerRequest;
use App\Http\Resources\ServerResource;
use App\Http\Resources\SiteResource;
use App\Http\Resources\TaskResource;
use App\Jobs\TestServerConnection;
use App\Models\Server;
use App\Recipes\ProvisionServer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ServerController extends Controller
{
    public function index(Request $request): Response
    {
        $servers = $request->user()->servers()->with('sshKey')->orderBy('name')->get();

        return Inertia::render('Servers/Index', [
            'servers' => ServerResource::collection($servers)->resolve(),
            // For the "Add server" modal's dropdown. Only public columns, selected explicitly.
            // A closure: skipped when the page only reloads `servers` (partial reload).
            'keys' => fn () => $request->user()->sshKeys()->orderBy('name')->get(['id', 'name', 'fingerprint']),
        ]);
    }

    public function store(StoreServerRequest $request): RedirectResponse
    {
        $server = $request->user()->servers()->create($request->validated());

        // Mark busy FIRST, then dispatch. (With the `sync` queue driver the job runs inside
        // dispatch(), so the other order would overwrite the job's result with "connecting".)
        $server->forceFill(['status' => ServerStatus::Connecting])->save();

        // dispatch() only writes a row to the `jobs` table (milliseconds);
        // a queue worker picks it up and does the slow SSH work.
        TestServerConnection::dispatch($server);

        Inertia::flash('success', 'Server added. Testing the connection…');

        return to_route('servers.show', $server);
    }

    public function show(Server $server): Response
    {
        Gate::authorize('view', $server);

        return Inertia::render('Servers/Show', [
            'server' => ServerResource::make($server->load('sshKey'))->resolve(),
            // For the Provision card's PHP version picker.
            'phpVersions' => ProvisionServer::PHP_VERSIONS,
            'defaultPhpVersion' => ProvisionServer::DEFAULT_PHP_VERSION,
            'ubuntuVersions' => ProvisionServer::UBUNTU_VERSIONS,
            'sites' => fn () => SiteResource::collection($server->sites()->orderBy('domain')->get())->resolve(),
            // The 10 latest tasks. A closure, so a poll asking only for `server` skips this query.
            'tasks' => fn () => TaskResource::collection(
                $server->tasks()->with('user')->latest()->limit(10)->get()
            )->resolve(),
        ]);
    }

    public function destroy(Server $server): RedirectResponse
    {
        Gate::authorize('delete', $server);

        $server->delete();
        Inertia::flash('success', "Server \"{$server->name}\" removed from Servio (nothing was changed on the server itself).");

        return to_route('servers.index');
    }
}
