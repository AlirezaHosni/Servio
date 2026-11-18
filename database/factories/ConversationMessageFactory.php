<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConversationMessage>
 */
class ConversationMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            ...ConversationMessage::userText('Why is the disk full?'),
        ];
    }

    /** An assistant message asking for one tool. */
    public function toolUse(string $name = 'run_command', array $input = ['server_id' => 1, 'script' => 'df -h', 'reason' => 'Check disk usage'], string $id = 'toolu_test1'): static
    {
        return $this->state([
            'role' => 'assistant',
            'content' => [
                ['type' => 'text', 'text' => 'Let me check.'],
                ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input],
            ],
            'stop_reason' => 'tool_use',
        ]);
    }
}
