<?php

namespace App\Listeners;

use App\Enums\ProvisionStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Models\Server;

/**
 * When a provisioning task ends, record the result on its server.
 *
 * Another listener of the same event as ResumeConversationAfterTask: RunTask doesn't know
 * provisioning exists, it just announces "task X ended". Found by event discovery, so it is
 * NOT registered by hand (and after adding it: `php artisan optimize:clear` if you cached).
 */
class MarkServerProvisioned
{
    public function handle(TaskFinished $event): void
    {
        $task = $event->task;

        // Only the server whose LATEST provisioning run is this task. An old run that ends
        // late can't overwrite the result of a newer one.
        $server = Server::where('provision_task_id', $task->id)->first();

        if ($server === null) {
            return; // not a provisioning task
        }

        $succeeded = $task->status === TaskStatus::Finished;

        $server->forceFill([
            'provision_status' => $succeeded ? ProvisionStatus::Provisioned : ProvisionStatus::Failed,
            'provisioned_at' => $succeeded ? now() : $server->provisioned_at,
        ])->save();
    }
}
