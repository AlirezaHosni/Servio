<?php

namespace App\Services\Ssh;

use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Exception\PasswordNeededException;
use Throwable;

/**
 * Checks a pasted private key and derives everything Servio stores about it.
 * Supports OpenSSH (ed25519, ecdsa, rsa) and old PEM ("BEGIN RSA PRIVATE KEY") formats.
 */
final class SshKeyParser
{
    /**
     * @return array{private_key: string, public_key: string, fingerprint: string}
     *
     * @throws SshException with a message that's safe to show in the form
     */
    public function parse(#[\SensitiveParameter] string $privateKey, #[\SensitiveParameter] ?string $passphrase = null): array
    {
        try {
            $key = PublicKeyLoader::loadPrivateKey(trim($privateKey)."\n", $passphrase ?: null);
        } catch (PasswordNeededException) {
            throw new SshException('This key is protected with a passphrase. Enter it below.');
        } catch (Throwable) {
            // Wrong passphrase and "not a key at all" look the same to phpseclib.
            throw new SshException($passphrase
                ? 'Could not read the key: the passphrase is wrong or this is not a private key.'
                : 'This is not a valid private key. Paste the whole file, including the BEGIN/END lines (not the .pub file).');
        }

        $public = $key->getPublicKey();

        return [
            // withPassword() with no argument = REMOVE the passphrase, then export in one
            // standard format. Decrypting a passphrase key costs 3-6s of bcrypt in pure PHP;
            // doing it once here instead of on every SSH connection keeps deploys fast.
            // At rest it's still encrypted, by APP_KEY (the model's `encrypted` cast).
            'private_key' => $key->withPassword()->toString('OpenSSH'),
            'public_key' => $public->toString('OpenSSH', ['comment' => 'servio']),
            'fingerprint' => 'SHA256:'.$public->getFingerprint('sha256'),
        ];
    }
}
