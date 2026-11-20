<?php

namespace App\Services\Ssh;

/**
 * The contract for "a connection to one server".
 *
 * Code that needs SSH depends on THIS interface, never on phpseclib directly.
 * - In the app, the container gives a PhpseclibConnection (real network).
 * - In tests, we give a fake that returns canned results (no server needed).
 */
interface SshConnection
{
    /**
     * Do the SSH handshake and return the server's host key.
     * Happens BEFORE login, so we can refuse an impostor before trusting it.
     *
     * @throws SshException when the server can't be reached
     */
    public function hostKey(): HostKey;

    /** @throws SshException when the server rejects our key */
    public function login(): void;

    /**
     * Run a short command and get ALL its output at the end.
     *
     * @throws SshException on timeout / lost connection
     */
    public function run(string $command, int $timeout = 60): CommandResult;

    /**
     * Run a (long) command and receive its output in chunks WHILE it runs.
     * $onOutput(string $chunk) is called for every piece of stdout/stderr that arrives;
     * if it returns true, the command is stopped (future "cancel" button).
     *
     * @return int the exit code (0 = success)
     *
     * @throws CommandTimedOutException when it runs longer than $timeout seconds
     * @throws SshException on a lost connection
     */
    public function stream(string $command, int $timeout, \Closure $onOutput): int;

    /**
     * Write $contents to a file on the server over SFTP (the same encrypted connection).
     *
     * For SECRETS (a site's .env): run() would put the data in a command line, and any user
     * on the server can see command lines with `ps` while they run. An upload never appears
     * on a command line.
     *
     * @throws SshException when the upload fails
     */
    public function upload(string $path, #[\SensitiveParameter] string $contents): void;

    public function disconnect(): void;
}
