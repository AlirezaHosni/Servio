<?php

namespace App\Listeners;

use App\Events\TaskFinished;
use App\Services\Assistant\ToolApprovals;

/**
 * When a task the assistant asked for finishes, give Claude the result and continue.
 *
 * Found by Laravel's event discovery (a class in app/Listeners with a typed handle()), so
 * it is NOT also registered by hand: that would run it twice. Note: `php artisan optimize`
 * caches the discovered list; after adding a listener, clear it (optimize:clear).
 */
class ResumeConversationAfterTask
{
    public function __construct(private readonly ToolApprovals $approvals) {}

    public function handle(TaskFinished $event): void
    {
        $this->approvals->taskFinished($event->task);
    }
}
