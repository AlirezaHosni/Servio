<?php

namespace App\Services\Assistant\Tools;

use App\Enums\SiteStatus;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;

/** Deploy a site from git with its saved settings (the "Deploy" button). */
final class DeploySiteTool extends ServerTaskTool
{
    public function name(): string
    {
        return 'deploy_site';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Deploy a site: fetch its saved branch from its saved git repository into the site folder and run its saved '
                .'deploy script (composer install, migrations…), then reload PHP-FPM. Uses the settings stored in Servio; you cannot change '
                .'the repository, branch or script with this tool. The result ends with the deployed commit. A human must approve it.',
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
            $site->repository === null => "{$site->domain} has no repository yet. The user must connect one on the site page.",
            $site->deploy_key === null => "{$site->domain} has no deploy key yet. Run its setup again first.",
            $site->status !== SiteStatus::Active => "{$site->domain} is {$site->status->value}. Only an active site can be deployed.",
            default => null,
        };
    }

    public function summary(array $input, User $user): string
    {
        $site = $this->site($input['site_id'] ?? null, $user);

        return $site
            ? "Deploy {$site->domain}: fetch {$site->branch} from {$site->repository} and run its deploy script"
            : 'Deploy a site';
    }

    public function createTask(ToolCall $call, User $approver): Task
    {
        return $this->actions->deploySite($this->siteOrFail($call->input, $call->conversation->user), $approver);
    }
}
