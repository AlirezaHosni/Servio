<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * A safe tool: it only READS (Servio's database, or a fixed read-only command on a server
 * like get_site_versions), so it runs without approval. Its risk() is always Read.
 */
interface RunsImmediately extends Tool
{
    /** @param array<string, mixed> $input already validated */
    public function run(array $input, User $user): ToolResult;
}
