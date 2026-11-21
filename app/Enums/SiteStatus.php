<?php

namespace App\Enums;

/**
 * sites.status:   creating → active | failed      deleting → (row removed) | failed
 *                  active → deploying → active (also when the deploy fails: the site still runs)
 *                  active → securing  → active (also when SSL fails: the site keeps its old config)
 */
enum SiteStatus: string
{
    case Creating = 'creating';   // the create task is queued or running
    case Active = 'active';       // nginx serves it
    case Failed = 'failed';       // the last create or delete task failed (see its log)
    case Deleting = 'deleting';   // the delete task is queued or running
    case Deploying = 'deploying'; // a deploy task is queued or running
    case Securing = 'securing';   // an SSL certificate task is queued or running

    /** A task is working on it: no other create/delete/deploy/SSL task may start. */
    public function isBusy(): bool
    {
        return in_array($this, [self::Creating, self::Deleting, self::Deploying, self::Securing], true);
    }
}
