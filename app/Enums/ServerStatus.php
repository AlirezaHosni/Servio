<?php

namespace App\Enums;

/**
 * A "backed enum": each case has a string value that is what's stored in the DB.
 * The model casts the column to this enum, so in PHP you compare
 * $server->status === ServerStatus::Connected instead of magic strings.
 */
enum ServerStatus: string
{
    case New = 'new';               // added, never tested
    case Connecting = 'connecting'; // a test job is queued/running
    case Connected = 'connected';   // last test succeeded
    case Failed = 'failed';         // last test failed (see servers.last_error)

    /** Is a background job working on it? (the UI polls while this is true) */
    public function isBusy(): bool
    {
        return $this === self::Connecting;
    }
}
