<?php

namespace App\Services\Ssh;

use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Exception\ServiceUnavailableException;
use phpseclib4\Net\SFTP;
use Throwable;

/**
 * The real SSH connection, built on phpseclib (pure PHP: works on Windows/WAMP
 * without the ext-ssh2 extension). This is the ONLY class that knows phpseclib exists.
 *
 * SFTP, not plain SSH2: SFTP extends SSH2 (exec() works exactly the same) and adds file
 * uploads. Its SFTP subsystem only starts on the first SFTP call, so commands-only
 * connections behave as before.
 */
final class PhpseclibConnection implements SshConnection
{
    private SFTP $ssh;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        // #[\SensitiveParameter]: if an exception happens, PHP hides these values
        // in stack traces, so keys never end up in log files.
        #[\SensitiveParameter] private readonly string $privateKey,
        // 20s, close to OpenSSH's own patience (~21s on Windows). 10s was too short behind a
        // VPN tunnel (Xray/TUN), whose FIRST connection to a new host can stall for >10s.
        private readonly int $connectTimeout = 20,
    ) {
        // Nothing happens on the network yet: phpseclib connects lazily.
        $this->ssh = new SFTP($host, $port, $connectTimeout);
    }

    public function hostKey(): HostKey
    {
        // Workaround for a phpseclib bug: while waiting for the server's "SSH-2.0-..." banner it
        // treats a stream_select() timeout (returns 0) as data being ready, then blocks in
        // stream_get_line() for PHP's default_socket_timeout (60s!). The socket copies this
        // setting when it's CREATED, so lowering it around the connect bounds the wait
        // to ~2x connectTimeout. Seen in practice: a VPN/proxy that accepts every TCP connection.
        $previous = ini_set('default_socket_timeout', (string) $this->connectTimeout);

        try {
            // Opens the TCP socket + does the key exchange. No credentials are sent yet.
            $line = $this->ssh->getServerPublicHostKey();
        } catch (ServiceUnavailableException $e) {
            // Port closed / host down / DNS failure / TCP timeout: phpseclib's message has the OS error text.
            throw new ServerUnreachableException($e->getMessage().'.', previous: $e);
        } catch (Throwable $e) {
            throw new ServerUnreachableException(
                "No SSH server answered on {$this->host}:{$this->port}. Check the IP and port, ".
                'and that a firewall allows SSH from this machine.',
                previous: $e,
            );
        } finally {
            ini_set('default_socket_timeout', $previous);
        }

        if ($line === null) {
            throw new SshException('The server failed to prove it owns its host key (invalid signature).');
        }

        return HostKey::fromOpenSsh($line);
    }

    public function login(): void
    {
        try {
            $key = PublicKeyLoader::loadPrivateKey($this->privateKey); // stored without passphrase: fast
            $ok = $this->ssh->login($this->username, $key);
        } catch (Throwable $e) {
            throw new SshException("Login failed: {$e->getMessage()}", previous: $e);
        }

        if (! $ok) {
            throw new SshException(
                "The server rejected the key for user \"{$this->username}\". ".
                "Is this key's public key in ~{$this->username}/.ssh/authorized_keys on the server?"
            );
        }
    }

    public function run(string $command, int $timeout = 60): CommandResult
    {
        $this->ssh->setTimeout($timeout);

        try {
            $output = $this->ssh->exec($command);
        } catch (Throwable $e) {
            throw new SshException("Command failed: {$e->getMessage()}", previous: $e);
        }

        if ($this->ssh->isTimeout()) {
            throw new SshException("Command timed out after {$timeout}s.");
        }

        return new CommandResult((string) $output, $this->ssh->getExitStatus() ?? -1);
    }

    public function stream(string $command, int $timeout, \Closure $onOutput): int
    {
        $this->ssh->setTimeout($timeout);

        try {
            // With a callback, phpseclib passes each packet of output as it arrives
            // (instead of collecting it all), and closes the channel if we return true.
            $this->ssh->exec($command, fn (string $chunk) => $onOutput($chunk));
        } catch (Throwable $e) {
            throw new SshException("Lost the connection while the command was running: {$e->getMessage()}", previous: $e);
        }

        if ($this->ssh->isTimeout()) {
            throw new CommandTimedOutException("The command was still running after {$timeout}s and was stopped.");
        }

        // null = the server never sent an exit status (e.g. we cancelled it): treat as failure.
        return $this->ssh->getExitStatus() ?? -1;
    }

    public function upload(string $path, #[\SensitiveParameter] string $contents): void
    {
        try {
            $this->ssh->put($path, $contents); // SOURCE_STRING: $contents is the data, not a local file
        } catch (Throwable $e) {
            // Only the path in the message: never the contents.
            throw new SshException("Couldn't upload {$path}: {$e->getMessage()}", previous: $e);
        }
    }

    public function disconnect(): void
    {
        $this->ssh->disconnect();
    }
}
