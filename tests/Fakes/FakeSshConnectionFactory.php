<?php

namespace Tests\Fakes;

use App\Models\Server;
use App\Services\Ssh\SshConnection;
use App\Services\Ssh\SshConnectionFactory;

/**
 * Hands out fake connections IN ORDER, one per make() call, so a test can script
 * "unreachable the first time, fine the second" (a VPN warming up).
 * When the list runs out, the last connection keeps being returned.
 */
class FakeSshConnectionFactory implements SshConnectionFactory
{
    /** @var list<FakeSshConnection> */
    private array $connections;

    /** How many connections were opened: = connection attempts. */
    public int $made = 0;

    public function __construct(FakeSshConnection ...$connections)
    {
        $this->connections = $connections ?: [new FakeSshConnection];
    }

    public function make(Server $server): SshConnection
    {
        $this->made++;

        return $this->connections[$this->made - 1] ?? end($this->connections);
    }
}
