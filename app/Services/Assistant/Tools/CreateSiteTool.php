<?php

namespace App\Services\Assistant\Tools;

use App\Enums\ProvisionStatus;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Recipes\CreateSite;
use App\Rules\Domain;

/** Create an nginx site on a provisioned server (the "Add site" form). */
final class CreateSiteTool extends ServerTaskTool
{
    public function name(): string
    {
        return 'create_site';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Create a site on a provisioned server: its folder /home/servio/<domain>, a placeholder page, an nginx config '
                .'for the domain using the server\'s PHP, and a deploy key for git. Does not deploy code or set up HTTPS (use deploy_site '
                .'and issue_certificate after). The domain\'s DNS should point at the server. A human must approve it.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'server_id' => ['type' => 'integer', 'description' => 'Which server, from list_servers.'],
                    'domain' => ['type' => 'string', 'description' => 'The domain, like shop.example.com (no http://, no path).'],
                    'web_directory' => ['type' => 'string', 'description' => 'The folder inside the site that nginx serves. Default "public" (Laravel).'],
                    'reason' => self::reasonProperty(),
                ],
                'required' => ['server_id', 'domain', 'reason'],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        $input = self::normalize($input);

        if ($error = $this->invalid($input, [
            'server_id' => ['required', 'integer'],
            'domain' => ['required', 'string', new Domain],
            'web_directory' => ['required', 'string', 'max:100', 'regex:'.CreateSite::WEB_DIRECTORY_PATTERN],
        ])) {
            return $error;
        }

        $server = $this->server($input['server_id'], $user);

        return match (true) {
            $server === null => "No server with id {$input['server_id']} among your servers. Use list_servers to see them.",
            $server->provision_status !== ProvisionStatus::Provisioned => "{$server->name} isn't provisioned yet. Provision it first (provision_server).",
            $server->sites()->where('domain', $input['domain'])->exists() => "{$server->name} already has a site for {$input['domain']}.",
            default => null,
        };
    }

    public function summary(array $input, User $user): string
    {
        $input = self::normalize($input);
        $server = $this->server($input['server_id'] ?? null, $user);

        return $server && $input['domain'] !== ''
            ? "Create site {$input['domain']} on {$server->name} (serves /home/servio/{$input['domain']}/{$input['web_directory']})"
            : 'Create a site';
    }

    public function createTask(ToolCall $call, User $approver): Task
    {
        $input = self::normalize($call->input);
        $server = $this->server($input['server_id'] ?? null, $call->conversation->user)
            ?? throw new \RuntimeException('The server no longer exists.');

        return $this->actions->createSite($server, $input['domain'], $input['web_directory'], $approver)->task;
    }

    /** The same clean-up as StoreSiteRequest: "  Shop.COM " → "shop.com", "/public/" → "public". */
    private static function normalize(array $input): array
    {
        return [
            ...$input,
            'domain' => strtolower(trim(is_string($input['domain'] ?? null) ? $input['domain'] : '')),
            'web_directory' => trim(trim(is_string($input['web_directory'] ?? null) ? $input['web_directory'] : ''), '/') ?: 'public',
        ];
    }
}
