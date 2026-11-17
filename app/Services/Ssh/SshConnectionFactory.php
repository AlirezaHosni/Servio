<?php

namespace App\Services\Ssh;

use App\Models\Server;

/**
 * Creates a (not yet connected) SshConnection for a server.
 * Bound to PhpseclibConnectionFactory in AppServiceProvider; swapped for a fake in tests.
 */
interface SshConnectionFactory
{
    public function make(Server $server): SshConnection;
}
