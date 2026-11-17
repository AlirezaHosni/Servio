<?php

namespace App\Services\Ssh;

/**
 * The server's host key is not the one we saw the first time.
 * Either the server was reinstalled... or someone is impersonating it (man-in-the-middle).
 * We can't tell which, so we refuse to connect until a human decides.
 */
class HostKeyMismatchException extends SshException
{
    public static function for(string $expected, HostKey $actual): self
    {
        return new self(
            "Host key changed! Expected {$expected}, but the server presented {$actual->fingerprint} ({$actual->type}). ".
            'If you reinstalled this server, reset its host key. Otherwise someone may be intercepting the connection.'
        );
    }
}
