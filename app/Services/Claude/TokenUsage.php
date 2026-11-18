<?php

namespace App\Services\Claude;

/**
 * How many tokens one request used: this is what the API bills.
 *
 * input       = new (uncached) input tokens        → full price
 * cacheWrite  = input tokens written to the cache  → a bit more than full price, once
 * cacheRead   = input tokens read from the cache   → a small fraction of the price
 * output      = tokens Claude wrote (incl. thinking) → the most expensive kind
 */
final readonly class TokenUsage
{
    public function __construct(
        public int $input = 0,
        public int $output = 0,
        public int $cacheRead = 0,
        public int $cacheWrite = 0,
    ) {}

    /** @param array<string, mixed> $usage the API's "usage" object */
    public static function fromArray(array $usage): self
    {
        return new self(
            input: (int) ($usage['input_tokens'] ?? 0),
            output: (int) ($usage['output_tokens'] ?? 0),
            cacheRead: (int) ($usage['cache_read_input_tokens'] ?? 0),
            cacheWrite: (int) ($usage['cache_creation_input_tokens'] ?? 0),
        );
    }
}
