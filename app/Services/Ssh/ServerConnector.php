<?php

namespace App\Services\Ssh;

use App\Models\Server;
use Illuminate\Support\Sleep;

/**
 * "Give me a logged-in, VERIFIED connection to this server."
 *
 * Every feature that runs commands (test connection, provisioning, deploys…)
 * goes through here, so the host key check can never be forgotten.
 */
final class ServerConnector
{
    /** 1 retry: enough for a VPN tunnel / network blip, without hiding a server that's really down. */
    public const CONNECT_ATTEMPTS = 2;

    public const RETRY_DELAY_SECONDS = 2;

    // The container injects the bound implementation (real in the app, fake in tests).
    public function __construct(private readonly SshConnectionFactory $factory) {}

    /**
     * @throws HostKeyMismatchException
     * @throws ServerUnreachableException
     * @throws SshException
     */
    public function connect(Server $server): SshConnection
    {
        [$ssh, $hostKey] = $this->handshake($server);

        try {
            // Known server: the key MUST match what we saved the first time.
            // hash_equals() = constant-time comparison (good habit for anything secret-ish).
            if ($server->host_key_fingerprint !== null
                && ! hash_equals($server->host_key_fingerprint, $hostKey->fingerprint)) {
                throw HostKeyMismatchException::for($server->host_key_fingerprint, $hostKey);
            }

            $ssh->login();
        } catch (SshException $e) {
            $ssh->disconnect();
            throw $e; // host key / login problems: never retried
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

    /**
     * Open the connection and get the host key, retrying ONLY "unreachable" failures.
     *
     * @return array{0: SshConnection, 1: HostKey}
     *
     * @throws ServerUnreachableException after the last attempt
     */
    private function handshake(Server $server): array
    {
        for ($attempt = 1; ; $attempt++) {
            $ssh = $this->factory->make($server); // a FRESH connection each attempt

            try {
                return [$ssh, $ssh->hostKey()];
            } catch (ServerUnreachableException $e) {
                $ssh->disconnect();

                if ($attempt >= self::CONNECT_ATTEMPTS) {
                    throw $e;
                }

                // Laravel's Sleep instead of PHP's sleep(): tests can Sleep::fake() it,
                // so they don't really wait and can assert the pause happened.
                Sleep::for(self::RETRY_DELAY_SECONDS)->seconds();
            }
        }
    }
}
