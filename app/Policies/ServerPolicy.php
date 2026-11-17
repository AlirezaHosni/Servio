<?php

namespace App\Policies;

use App\Models\Server;
use App\Models\User;

/**
 * Laravel finds this automatically (Models\Server → Policies\ServerPolicy).
 * Used via Gate::authorize('view', $server) in controllers; a failure = 403.
 *
 * Without it, any logged-in user could open /servers/5 and see someone else's server
 * just by changing the ID in the URL (an "IDOR" bug: Insecure Direct Object Reference).
 */
class ServerPolicy
{
    public function view(User $user, Server $server): bool
    {
        return $server->user_id === $user->id;
    }

    public function update(User $user, Server $server): bool
    {
        return $server->user_id === $user->id;
    }

    public function delete(User $user, Server $server): bool
    {
        return $server->user_id === $user->id;
    }
}
