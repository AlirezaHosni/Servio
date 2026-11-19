<?php

namespace App\Services\Assistant\Tools;

/**
 * What goes back to Claude for one tool call (the tool_result block's content + is_error).
 *
 * isError = "the tool itself couldn't do it" (bad input, not allowed, rejected, crashed).
 * A command that RAN and exited with code 1 is not an error of the tool: it's a result
 * Claude should read (that's often exactly the information it was looking for).
 */
final readonly class ToolResult
{
    public function __construct(
        public string $content,
        public bool $isError = false,
    ) {}

    public static function error(string $message): self
    {
        return new self($message, isError: true);
    }
}
