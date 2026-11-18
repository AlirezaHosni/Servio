<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'user_id' => fn (array $attributes) => Server::find($attributes['server_id'])->user_id,
            'name' => 'Run command',
            'script' => 'echo hello',
            'timeout' => 600,
        ];
    }
}
