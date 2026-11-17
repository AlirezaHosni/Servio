<?php

namespace App\Services\Ssh;

final readonly class CommandResult
{
    public function __construct(
        public string $output,   // stdout + stderr
        public int $exitCode,    // 0 = success in Unix; anything else = failure
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }
}
