<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/** A safe tool: only reads Servio's own database, so it runs without approval. */
interface RunsImmediately extends Tool
{
    /** @param array<string, mixed> $input already validated */
    public function run(array $input, User $user): ToolResult;
}
