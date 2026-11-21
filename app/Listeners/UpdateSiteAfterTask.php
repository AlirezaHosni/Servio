<?php

namespace App\Listeners;

use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Models\Site;
use Carbon\CarbonImmutable;

/**
 * When a site's create, delete or deploy task ends, record the result.
 *
 *   creating  + finished → active (and store the deploy key it printed)
 *   creating  + failed   → failed
 *   deleting  + finished → the row is removed
 *   deleting  + failed   → failed (try again)
 *   deploying + either   → active: a failed deploy doesn't take the site down; the
 *                          deployment row (RecordDeploymentResult) keeps the outcome
 *   securing  + finished → active, ssl_enabled, and the expiry date it printed
 *   securing  + failed   → active (nginx kept its previous config)
 *
 * Found by event discovery (not registered by hand). Only the site whose LATEST task this
 * is, so an old run ending late can't overwrite a newer one.
 */
class UpdateSiteAfterTask
{
    /** What CreateSite's ssh-keygen prints: type, base64 key, comment. Anything else is ignored. */
    private const DEPLOY_KEY_PATTERN = '#^ssh-ed25519 [A-Za-z0-9+/]+={0,3} servio-deploy@[a-z0-9.-]+$#';

    public function handle(TaskFinished $event): void
    {
        $task = $event->task;
        $site = Site::where('task_id', $task->id)->first();

        if ($site === null || ! $site->status->isBusy()) {
            return;
        }

        $succeeded = $task->status === TaskStatus::Finished;

        match ($site->status) {
            SiteStatus::Deploying => $site->forceFill(['status' => SiteStatus::Active])->save(),

            // A failed SSL task leaves nginx as it was (apply_config undoes a rejected config),
            // so only a success changes what's stored.
            SiteStatus::Securing => $site->forceFill($succeeded ? [
                'status' => SiteStatus::Active,
                'ssl_enabled' => true,
                'certificate_expires_at' => $this->expiry($task->marker('CERTIFICATE_EXPIRES')),
            ] : ['status' => SiteStatus::Active])->save(),

            SiteStatus::Deleting => $succeeded
                ? $site->delete() // gone from the server, so gone from Servio (the task log stays)
                : $site->forceFill(['status' => SiteStatus::Failed])->save(),

            SiteStatus::Creating => $site->forceFill([
                'status' => $succeeded ? SiteStatus::Active : SiteStatus::Failed,
                'deploy_key' => $this->deployKey($task->marker('DEPLOY_KEY')) ?? $site->deploy_key,
            ])->save(),
        };
    }

    /** IssueCertificate's expiry line, only if it's exactly the UTC date format it prints. */
    private function expiry(?string $value): ?CarbonImmutable
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value)
            ? CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, 'UTC')
            : null;
    }

    /** The public key from the task's output, only if it looks exactly like one. */
    private function deployKey(?string $value): ?string
    {
        return $value !== null && preg_match(self::DEPLOY_KEY_PATTERN, $value) ? $value : null;
    }
}
