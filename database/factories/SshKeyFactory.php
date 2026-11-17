<?php

namespace Database\Factories;

use App\Models\SshKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use phpseclib4\Crypt\EC;

/**
 * @extends Factory<SshKey>
 */
class SshKeyFactory extends Factory
{
    public function definition(): array
    {
        // A REAL freshly generated Ed25519 key (fast: ~1ms), so tests exercise real parsing.
        $key = EC::createKey('Ed25519');
        $public = $key->getPublicKey();

        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->word().'-key',
            'private_key' => $key->toString('OpenSSH'),
            'public_key' => $public->toString('OpenSSH', ['comment' => 'servio']),
            'fingerprint' => 'SHA256:'.$public->getFingerprint('sha256'),
        ];
    }
}
