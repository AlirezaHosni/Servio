<?php

namespace App\Services\Ssh;

use App\Models\Server;

final class PhpseclibConnectionFactory implements SshConnectionFactory
{
    public function make(Server $server): SshConnection
    {
        return new PhpseclibConnection(
            host: $server->ip_address,
            port: $server->ssh_port,
            username: $server->ssh_user,
            privateKey: $server->sshKey->private_key, // decrypted from APP_KEY by the `encrypted` cast
        );
    }
}
