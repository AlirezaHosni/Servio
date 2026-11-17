<?php

namespace App\Services\Ssh;

use App\Models\Server;

/**
 * "Give me a logged-in, VERIFIED connection to this server."
 *
 * Every feature that runs commands (test connection, provisioning, deploys…)
 * goes through here, so the host key check can never be forgotten.
 */
final class ServerConnector
{
    // The container injects the bound implementation (real in the app, fake in tests).
    public function __construct(private readonly SshConnectionFactory $factory) {}

    /**
     * @throws HostKeyMismatchException
     * @throws SshException
     */
    public function connect(Server $server): SshConnection
    {
        $ssh = $this->factory->make($server);

        try {
            $hostKey = $ssh->hostKey();

            // Known server: the key MUST match what we saved the first time.
            // hash_equals() = constant-time comparison (good habit for anything secret-ish).
            if ($server->host_key_fingerprint !== null
                && ! hash_equals($server->host_key_fingerprint, $hostKey->fingerprint)) {
                throw HostKeyMismatchException::for($server->host_key_fingerprint, $hostKey);
            }

            $ssh->login();
        } catch (SshException $e) {
            $ssh->disconnect();
            throw $e;
        }

        // Trust On First Use (TOFU): remember the key after the first SUCCESSFUL login.
        // (Pinning only after login means a typo'd IP never gets pinned.)
        if ($server->host_key_fingerprint === null) {
            $server->forceFill([
                'host_key_type' => $hostKey->type,
                'host_key_fingerprint' => $hostKey->fingerprint,
            ])->save();
        }

        return $ssh;
    }
}
