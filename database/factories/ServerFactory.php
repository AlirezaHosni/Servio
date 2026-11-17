<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            // The key must belong to the SAME user as the server.
            'ssh_key_id' => fn (array $attributes) => SshKey::factory()->create(['user_id' => $attributes['user_id']]),
            'name' => fake()->unique()->slug(2),
            'ip_address' => fake()->unique()->ipv4(),
            'ssh_port' => 22,
            'ssh_user' => 'root',
        ];
    }

    /** A server whose host key was already pinned by an earlier connection. */
    public function pinned(string $fingerprint = 'SHA256:pinned-fingerprint'): static
    {
        return $this->state(fn () => [])->afterMaking(function ($server) use ($fingerprint) {
            $server->forceFill(['host_key_type' => 'ssh-ed25519', 'host_key_fingerprint' => $fingerprint]);
        });
    }
}
