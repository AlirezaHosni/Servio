<?php

namespace App\Services\Assistant\Tools;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

/** "Which sites are there, and in what state?" Reads Servio's database → no approval. */
final class ListSitesTool implements RunsImmediately
{
    public function name(): string
    {
        return 'list_sites';
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "List the sites on the user's servers: id, server, domain, status, HTTPS, PHP, repository and branch, the last "
                .'deploy, and the Laravel/PHP versions from the last version check. Call this to find the site_id for other site tools.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'server_id' => ['type' => 'integer', 'description' => 'Only the sites on this server (optional).'],
                ],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        $validator = Validator::make($input, ['server_id' => ['sometimes', 'integer']]);

        if ($validator->fails()) {
            return 'Invalid input: '.$validator->errors()->first();
        }

        return isset($input['server_id']) && ! $user->servers()->whereKey((int) $input['server_id'])->exists()
            ? "No server with id {$input['server_id']} among your servers. Use list_servers to see them."
            : null;
    }

    public function summary(array $input, User $user): string
    {
        return 'List your sites';
    }

    public function run(array $input, User $user): ToolResult
    {
        // Only what Claude needs. NOT the deploy key or the deploy script (a script may hold
        // tokens), and never anything from .env: everything sent here leaves our network.
        $sites = Site::query()
            ->whereIn('server_id', $user->servers()->select('id'))
            ->when(isset($input['server_id']), fn ($query) => $query->where('server_id', (int) $input['server_id']))
            ->with(['server:id,name', 'deployments' => fn ($query) => $query->limit(1)])
            ->orderBy('domain')
            ->get()
            ->map(fn (Site $site) => [
                'id' => $site->id,
                'server' => ['id' => $site->server_id, 'name' => $site->server->name],
                'domain' => $site->domain,
                'status' => $site->status->value,
                'https' => $site->ssl_enabled,
                'certificate_expires' => $site->certificate_expires_at?->toDateString(),
                'php' => $site->php_version,
                'repository' => $site->repository,
                'branch' => $site->repository ? $site->branch : null,
                'last_deploy' => ($deployment = $site->deployments->first()) ? [
                    'status' => $deployment->status->value,
                    'commit' => $deployment->commit ? substr($deployment->commit, 0, 12) : null,
                    'at' => $deployment->created_at->toIso8601String(),
                ] : null,
                'versions' => $site->versions_checked_at ? [
                    'laravel' => $site->laravel_version,
                    'php_runtime' => $site->php_runtime_version,
                    'php_required_by_app' => $site->php_constraint,
                    'checked_at' => $site->versions_checked_at->toIso8601String(),
                ] : null,
            ]);

        return new ToolResult($sites->isEmpty()
            ? 'No sites yet.'
            : json_encode($sites, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
