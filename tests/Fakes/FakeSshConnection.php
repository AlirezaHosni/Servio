<?php

namespace Tests\Fakes;

use App\Services\Ssh\CommandResult;
use App\Services\Ssh\CommandTimedOutException;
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

    /**
     * Optional: decide the result from the (decoded) script itself, for code that sends
     * scripts through RemoteScript::command(), where an exact-command map is impractical.
     *
     * @var (\Closure(string $script, string $command): CommandResult)|null
     */
    public ?\Closure $runHandler = null;

    /** @var array<string, string> path => contents, from upload() */
    public array $uploads = [];

    public function run(string $command, int $timeout = 60): CommandResult
    {
        $this->commands[] = $command;

        if ($this->runHandler !== null) {
            $script = preg_match("/^printf '%s' '([A-Za-z0-9+\/=]*)' \| base64 -d \| bash -s$/", $command, $m)
                ? base64_decode($m[1])
                : $command;

            return ($this->runHandler)($script, $command);
        }

        // Default: what TestServerConnection::OS_COMMAND prints on Ubuntu 24.04.
        return $this->results[$command] ?? new CommandResult("ubuntu\n24.04\nUbuntu 24.04.1 LTS\n", 0);
    }

    public function upload(string $path, #[\SensitiveParameter] string $contents): void
    {
        $this->uploads[$path] = $contents;
    }

    /** What stream() "prints", chunk by chunk. */
    public array $streamChunks = ["hello\n"];

    public int $streamExitCode = 0;

    public bool $streamTimesOut = false;

    /** If set, the fake stops early when $onOutput returns true (cancel) and records it. */
    public bool $cancelled = false;

    public function stream(string $command, int $timeout, \Closure $onOutput): int
    {
        $this->commands[] = $command;

        foreach ($this->streamChunks as $chunk) {
            if ($onOutput($chunk) === true) {
                $this->cancelled = true;

                return -1;
            }
        }

        if ($this->streamTimesOut) {
            throw new CommandTimedOutException("The command was still running after {$timeout}s and was stopped.");
        }

        return $this->streamExitCode;
    }

    /** The scripts sent with RemoteScript::command(), decoded back to plain text. */
    public function decodedScripts(): array
    {
        return array_values(array_filter(array_map(
            fn (string $command) => preg_match("/^printf '%s' '([A-Za-z0-9+\/=]*)' \| base64 -d \| bash -s$/", $command, $m)
                ? base64_decode($m[1])
                : null,
            $this->commands,
        )));
    }

    public function disconnect(): void
    {
        $this->disconnected = true;
    }
}
