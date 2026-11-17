<?php

namespace App\Services\Ssh;

/**
 * A server's public host key, identified by its fingerprint.
 * `readonly` = immutable value object: once made, it can't change.
 */
final readonly class HostKey
{
    public function __construct(
        public string $type,         // e.g. "ssh-ed25519"
        public string $fingerprint,  // e.g. "SHA256:wgpoHJUC..."
    ) {}

    /**
     * From the OpenSSH one-line format: "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA..."
     *
     * Fingerprint = base64(sha256(raw key bytes)) without "=" padding: exactly what
     * `ssh-keygen -lf` and the "authenticity of host can't be established" prompt show,
     * so you can compare it with what your own terminal says.
     */
    public static function fromOpenSsh(string $line): self
    {
        [$type, $base64] = explode(' ', trim($line), 3) + [1 => ''];

        $raw = base64_decode($base64, strict: true);

        if ($raw === false || $raw === '') {
            throw new SshException('The server sent an unreadable host key.');
        }

        return new self($type, 'SHA256:'.rtrim(base64_encode(hash('sha256', $raw, true)), '='));
    }
}
