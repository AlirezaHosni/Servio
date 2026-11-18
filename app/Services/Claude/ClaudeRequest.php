<?php

namespace App\Services\Claude;

/**
 * What we ask Claude, in the API's own JSON shape (snake_case: tool_use_id, input_schema…).
 *
 * Messages are plain arrays on purpose: they are stored in the database exactly like this
 * and sent back unchanged on the next request (the API checks the history it gets back).
 */
final readonly class ClaudeRequest
{
    /**
     * @param  list<array{role: string, content: string|list<array<string, mixed>>}>  $messages
     * @param  string  $system  instructions for Claude (who it is, the rules)
     * @param  list<array<string, mixed>>  $tools  tool definitions: name, description, input_schema
     * @param  int|null  $maxTokens  null = config('services.anthropic.max_tokens')
     * @param  bool  $thinking  let Claude think before answering (adaptive: it decides how much)
     */
    public function __construct(
        public array $messages,
        public string $system = '',
        public array $tools = [],
        public ?int $maxTokens = null,
        public bool $thinking = true,
    ) {}
}
