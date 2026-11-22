<?php

namespace App\Services\Assistant\Tools;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Recipes\ProvisionServer;
use Illuminate\Validation\Rule;

/** Install nginx, PHP-FPM, Composer and the firewall on a server (the "Provision" button). */
final class ProvisionServerTool extends ServerTaskTool
{
    public function name(): string
    {
        return 'provision_server';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Provision a server so it can host PHP sites: installs nginx, PHP-FPM with common extensions, Composer, git and a '
                .'UFW firewall (SSH, HTTP, HTTPS open), and creates the "servio" user that sites run as. Takes a few minutes. '
                .'Only for Ubuntu 22.04 or 24.04 servers whose connection test passed. Running it again on a provisioned server is safe. '
                .'A human must approve it.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'server_id' => ['type' => 'integer', 'description' => 'Which server, from list_servers.'],
                    'php_version' => ['type' => 'string', 'enum' => ProvisionServer::PHP_VERSIONS, 'description' => 'The PHP version to install (one per server).'],
                    'reason' => self::reasonProperty(),
                ],
                'required' => ['server_id', 'php_version', 'reason'],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        if ($error = $this->invalid($input, [
            'server_id' => ['required', 'integer'],
            'php_version' => ['required', 'string', Rule::in(ProvisionServer::PHP_VERSIONS)],
        ])) {
            return $error;
        }

        $server = $this->server($input['server_id'], $user);

        // The same checks as the button, BEFORE asking anyone to approve something that would
        // fail anyway. ServerActions checks them again when it runs.
        return match (true) {
            $server === null => "No server with id {$input['server_id']} among your servers. Use list_servers to see them.",
            $server->status !== ServerStatus::Connected => "{$server->name} hasn't passed a connection test yet. The user must run it in Servio first.",
            $server->provision_status === ProvisionStatus::Provisioning => "{$server->name} is already being provisioned.",
            default => ProvisionServer::unsupportedReason($server),
        };
    }

    public function summary(array $input, User $user): string
    {
        $server = $this->server($input['server_id'] ?? null, $user);
        $php = is_string($input['php_version'] ?? null) ? $input['php_version'] : '?';

        return $server
            ? "Provision {$server->name}: nginx, PHP {$php}-FPM, Composer and a firewall"
            : 'Provision a server';
    }

    public function createTask(ToolCall $call, User $approver): Task
    {
        $server = $this->server($call->input['server_id'] ?? null, $call->conversation->user)
            ?? throw new \RuntimeException('The server no longer exists.');

        return $this->actions->provision($server, (string) $call->input['php_version'], $approver);
    }
}
