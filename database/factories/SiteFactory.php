<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Site>
 */
class SiteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'domain' => fake()->unique()->domainWord().'.example.com',
            'web_directory' => 'public',
            'php_version' => '8.4',
        ];
    }

    public function active(): static
    {
        return $this->afterMaking(fn (Site $site) => $site->forceFill(['status' => 'active']));
    }
}
