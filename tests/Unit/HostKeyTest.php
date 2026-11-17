<?php

namespace Tests\Unit;

use App\Services\Ssh\HostKey;
use App\Services\Ssh\SshException;
use phpseclib4\Crypt\EC;
use PHPUnit\Framework\TestCase;

class HostKeyTest extends TestCase
{
    public function test_fingerprint_matches_the_openssh_format(): void
    {
        $public = EC::createKey('Ed25519')->getPublicKey();

        $hostKey = HostKey::fromOpenSsh($public->toString('OpenSSH'));

        // Our own calculation must equal phpseclib's (= what `ssh-keygen -lf` prints).
        $this->assertSame('ssh-ed25519', $hostKey->type);
        $this->assertSame('SHA256:'.$public->getFingerprint('sha256'), $hostKey->fingerprint);
        $this->assertStringEndsNotWith('=', $hostKey->fingerprint);
    }

    public function test_garbage_is_rejected(): void
    {
        $this->expectException(SshException::class);

        HostKey::fromOpenSsh('ssh-ed25519 !!!not-base64!!!');
    }
}
