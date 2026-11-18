<?php

namespace Database\Factories;

use App\Models\ConversationMessage;
use App\Models\ToolCall;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ToolCall>
 */
class ToolCallFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_message_id' => ConversationMessage::factory()->toolUse(),
            'conversation_id' => fn (array $attributes) => ConversationMessage::find($attributes['conversation_message_id'])->conversation_id,
            'tool_use_id' => 'toolu_'.Str::random(20),
            'name' => 'run_command',
            'input' => ['server_id' => 1, 'script' => 'df -h', 'reason' => 'Check disk usage'],
        ];
    }
}
