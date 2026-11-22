<?php

namespace App\Services\Assistant\Tools;

use App\Enums\SiteStatus;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Recipes\IssueCertificate;

/** HTTPS with a Let's Encrypt certificate (the "Turn on HTTPS" button). */
final class IssueCertificateTool extends ServerTaskTool
{
    public function name(): string
    {
        return 'issue_certificate';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Turn on HTTPS for a site with a free Let\'s Encrypt certificate (certbot on the server), then serve the site on '
                .'https:// and redirect http:// to it. Renews automatically. The domain\'s DNS must already point at the server: the task '
                .'checks this first and explains what is wrong if not. Only public domains (not .test or .local). Safe to run again. '
                .'A human must approve it.',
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
            ! IssueCertificate::isPublicDomain($site->domain) => "{$site->domain} is a test or local name: Let's Encrypt only issues certificates for public domains.",
            $site->status !== SiteStatus::Active => "{$site->domain} is {$site->status->value}. Only an active site can get a certificate.",
            default => null,
        };
    }

    public function summary(array $input, User $user): string
    {
        $site = $this->site($input['site_id'] ?? null, $user);

        return match (true) {
            $site === null => 'Turn on HTTPS for a site',
            $site->ssl_enabled => "Issue the HTTPS certificate for {$site->domain} again",
            default => "Turn on HTTPS for {$site->domain} (Let's Encrypt certificate; you accept their Subscriber Agreement)",
        };
    }

    public function createTask(ToolCall $call, User $approver): Task
    {
        return $this->actions->issueCertificate($this->siteOrFail($call->input, $call->conversation->user), $approver);
    }
}
