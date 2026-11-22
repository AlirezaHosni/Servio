<?php

namespace App\Services\Assistant\Tools;

use App\Enums\SiteStatus;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;

/**
 * Delete a site from its server (the "Delete" button). DESTRUCTIVE: the site's whole folder
 * is removed, so the approver must type the domain, like in the form.
 */
final class DeleteSiteTool extends ServerTaskTool implements RequiresTypedConfirmation
{
    public function name(): string
    {
        return 'delete_site';
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Destructive;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Permanently delete a site from its server: its nginx config, logs, SSL certificate, deploy key and its whole folder '
                .'/home/servio/<domain> with every file in it. This cannot be undone. Only use it when the user explicitly asked to delete '
                .'this exact site. A human must approve it and type the domain to confirm.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'site_id' => ['type' => 'integer', 'description' => 'Which site, from list_sites.'],
                    'reason' => self::reasonProperty(),
                ],
                'required' => ['site_id', 'reason'],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        if ($error = $this->invalid($input, ['site_id' => ['required', 'integer']])) {
            return $error;
        }

        $site = $this->site($input['site_id'], $user);

        return match (true) {
            $site === null => self::noSite($input['site_id']),
            $site->status->isBusy() => "A task is running for {$site->domain}. Wait for it to finish.",
            default => null,
        };
    }

    public function summary(array $input, User $user): string
    {
        $site = $this->site($input['site_id'] ?? null, $user);

        return $site
            ? "Delete site {$site->domain} from {$site->server->name}, with every file in {$site->path()}"
            : 'Delete a site';
    }

    public function confirmationText(array $input, User $user): ?string
    {
        return $this->site($input['site_id'] ?? null, $user)?->domain;
    }

    public function createTask(ToolCall $call, User $approver): Task
    {
        return $this->actions->deleteSite($this->siteOrFail($call->input, $call->conversation->user), $approver);
    }
}
