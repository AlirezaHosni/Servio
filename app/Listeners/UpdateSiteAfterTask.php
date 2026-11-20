<?php

namespace App\Listeners;

use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Events\TaskFinished;
use App\Models\Site;

/**
 * When a site's create or delete task ends, record the result.
 *
 *   creating + finished → active          deleting + finished → the row is removed
 *   creating + failed   → failed          deleting + failed   → failed (try again)
 *
 * A third listener of TaskFinished (event discovery: not registered by hand). Only the site
 * whose LATEST task this is, so an old run ending late can't overwrite a newer one.
 */
class UpdateSiteAfterTask
{
    public function handle(TaskFinished $event): void
    {
        $site = Site::where('task_id', $event->task->id)->first();

        if ($site === null || ! $site->status->isBusy()) {
            return;
        }

        $succeeded = $event->task->status === TaskStatus::Finished;

        if ($site->status === SiteStatus::Deleting && $succeeded) {
            $site->delete(); // gone from the server, so gone from Servio (the task log stays)

            return;
        }

        $site->forceFill(['status' => $succeeded ? SiteStatus::Active : SiteStatus::Failed])->save();
    }
}
