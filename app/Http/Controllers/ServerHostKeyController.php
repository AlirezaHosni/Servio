<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Jobs\TestServerConnection;
use App\Models\Server;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * DELETE /servers/{server}/host-key: "forget" the pinned host key.
 *
 * Servio's version of `ssh-keygen -R <host>`. Needed after a server is reinstalled
 * (new OS = new host key); otherwise Servio keeps refusing with "Host key changed!".
 *
 * ⚠ This turns off the man-in-the-middle protection for ONE connection: the next
 * connection pins whatever key it sees (trust on first use, again). So the UI asks
 * for confirmation, and the user should compare the new fingerprint with the server.
 */
class ServerHostKeyController extends Controller
{
    public function destroy(Server $server): RedirectResponse
    {
        // Same permission as changing the server: only its owner.
        Gate::authorize('update', $server);

        // A running test reads the pinned key; changing it underneath would be a race.
        if ($server->status->isBusy()) {
            Inertia::flash('error', 'A connection test is running. Try again when it has finished.');

            return back();
        }

        $server->forceFill([
            'host_key_type' => null,
            'host_key_fingerprint' => null,
            'status' => ServerStatus::Connecting,  // busy first, then dispatch (same as elsewhere)
            'last_error' => null,
        ])->save();

        // Re-test right away, so the new key gets pinned and shown for comparison.
        TestServerConnection::dispatch($server);

        Inertia::flash('success', 'Host key forgotten. Reconnecting to pin the new one: compare it with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the server.');

        return back();
    }
}
