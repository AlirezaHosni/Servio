<?php

namespace Tests\Fakes;

use App\Services\Ssh\CommandResult;
use App\Services\Ssh\HostKey;
use App\Services\Ssh\ServerUnreachableException;
use App\Services\Ssh\SshConnection;
use App\Services\Ssh\SshException;

/**
 * A pretend server. Configure how it behaves, then assert what the code did with it.
 * This is why the job depends on the SshConnection INTERFACE: tests run with no network.
 */
class FakeSshConnection implements SshConnection
{
    public bool $loggedIn = false;

    public bool $disconnected = false;

    /** @var list<string> */
    public array $commands = [];

    public function __construct(
        public HostKey $hostKey = new HostKey('ssh-ed25519', 'SHA256:fake-host-key'),
        public bool $reachable = true,
        public bool $acceptsLogin = true,
        /** @var array<string, CommandResult> command => result */
        public array $results = [],
    ) {}

    public function hostKey(): HostKey
    {
        if (! $this->reachable) {
            throw new ServerUnreachableException('Cannot connect to 203.0.113.10:22. Error 10060. A connection attempt failed.');
        }

        return $this->hostKey;
    }

    public function login(): void
    {
        if (! $this->acceptsLogin) {
            throw new SshException('The server rejected the key for user "root".');
        }

        $this->loggedIn = true;
    }

    public function run(string $command, int $timeout = 60): CommandResult
    {
        $this->commands[] = $command;

        return $this->results[$command] ?? new CommandResult("Ubuntu 24.04.1 LTS\n", 0);
    }

    public function disconnect(): void
    {
        $this->disconnected = true;
    }
}
