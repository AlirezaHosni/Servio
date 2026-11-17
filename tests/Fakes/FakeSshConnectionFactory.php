<?php

namespace Tests\Fakes;

use App\Models\Server;
use App\Services\Ssh\SshConnection;
use App\Services\Ssh\SshConnectionFactory;

class FakeSshConnectionFactory implements SshConnectionFactory
{
    public function __construct(public FakeSshConnection $connection = new FakeSshConnection) {}

    public function make(Server $server): SshConnection
    {
        return $this->connection;
    }
}
