<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Jobs\TestServerConnection;
use App\Models\Server;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * A single-action ("invokable") controller: POST /servers/{server}/connection-test.
 * Small, focused controllers beat one giant ServerController with 15 methods.
 */
class ServerConnectionTestController extends Controller
{
    public function __invoke(Server $server): RedirectResponse
    {
        Gate::authorize('update', $server);

        if ($server->status->isBusy()) {
            Inertia::flash('error', 'A connection test is already running.');

            return back();
        }

        // Busy first, then dispatch (see ServerController::store for why the order matters).
        $server->forceFill(['status' => ServerStatus::Connecting, 'last_error' => null])->save();
        TestServerConnection::dispatch($server);

        return back();
    }
}
