<?php

namespace App\Services\Claude;

/**
 * Claude's reply, as plain arrays in the API's JSON shape: ready to store in the database
 * and to send back as the next "assistant" message.
 */
final readonly class ClaudeResponse
{
    /**
     * @param  list<array<string, mixed>>  $content  blocks: text, thinking, tool_use…
     * @param  string  $stopReason  why Claude stopped: end_turn, tool_use, max_tokens, refusal…
     */
    public function __construct(
        public string $id,
        public string $model,
        public array $content,
        public string $stopReason,
        public TokenUsage $usage,
    ) {}

    /** @param array<string, mixed> $data the API's JSON response, decoded */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            model: (string) ($data['model'] ?? ''),
            content: array_values($data['content'] ?? []),
            stopReason: (string) ($data['stop_reason'] ?? ''),
            usage: TokenUsage::fromArray($data['usage'] ?? []),
        );
    }

    /** All text blocks joined: what Claude "said". Thinking blocks are not included. */
    public function text(): string
    {
        return implode("\n\n", array_column(
            array_filter($this->content, fn (array $block) => ($block['type'] ?? '') === 'text'),
            'text',
        ));
    }

    /**
     * The tools Claude asked to use, in order.
     *
     * @return list<array{id: string, name: string, input: array<string, mixed>}>
     */
    public function toolUses(): array
    {
        return array_values(array_filter($this->content, fn (array $block) => ($block['type'] ?? '') === 'tool_use'));
    }
}
