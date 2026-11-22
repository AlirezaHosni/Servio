<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * "Which servers can I work with?" Reads Servio's own database → no approval needed.
 */
final class ListServersTool implements RunsImmediately
{
    public function name(): string
    {
        return 'list_servers';
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "List the user's servers that Servio manages: id, name, connection status, "
                .'operating system and SSH user. Call this first to find the server_id for other tools.',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass], // no arguments
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        return null;
    }

    public function summary(array $input, User $user): string
    {
        return 'List your servers';
    }

    public function run(array $input, User $user): ToolResult
    {
        // Only what Claude needs. Deliberately NOT the IP address or key names: everything we
        // send leaves our network, so send the minimum (data minimisation).
        $servers = $user->servers()
            ->orderBy('name')
            ->get(['id', 'name', 'status', 'os_name', 'ssh_user', 'last_connected_at'])
            ->map(fn ($server) => [
                'id' => $server->id,
                'name' => $server->name,
                'status' => $server->status->value,
                'os' => $server->os_name,
                'ssh_user' => $server->ssh_user,
                'last_connected' => $server->last_connected_at?->toIso8601String(),
            ]);

        return new ToolResult($servers->isEmpty()
            ? 'The user has no servers in Servio yet.'
            : json_encode($servers, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
