<?php

namespace App\Listeners;

use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Models\Deployment;

/**
 * When a deploy task ends, record on its deployment row: finished or failed, and the commit
 * that is now live (the SERVIO_COMMIT=<hash> line DeploySite prints last).
 *
 * A fourth listener of TaskFinished. RunTask still knows nothing about deployments.
 */
class RecordDeploymentResult
{
    public function handle(TaskFinished $event): void
    {
        $deployment = Deployment::where('task_id', $event->task->id)
            ->where('status', DeploymentStatus::Running->value)
            ->first();

        if ($deployment === null) {
            return; // not a deploy task (or already recorded)
        }

        $commit = $event->task->marker('COMMIT');

        $deployment->forceFill([
            'status' => $event->task->status === TaskStatus::Finished ? DeploymentStatus::Finished : DeploymentStatus::Failed,
            // Text from a server: keep it only if it's a full git commit hash.
            'commit' => $commit !== null && preg_match('/^[0-9a-f]{40}$/', $commit) ? $commit : null,
        ])->save();
    }
}
