<?php

namespace App\Enums;

/**
 * sites.status:   creating → active | failed      deleting → (row removed) | failed
 */
enum SiteStatus: string
{
    case Creating = 'creating'; // the create task is queued or running
    case Active = 'active';     // nginx serves it
    case Failed = 'failed';     // the last create or delete task failed (see its log)
    case Deleting = 'deleting'; // the delete task is queued or running

    /** A task is working on it: no other create/delete may start. */
    public function isBusy(): bool
    {
        return $this === self::Creating || $this === self::Deleting;
    }
}
