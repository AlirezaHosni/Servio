<?php

namespace App\Enums;

/**
 * The life of a task:  pending → running → finished | failed | timed_out
 */
enum TaskStatus: string
{
    case Pending = 'pending';     // queued, no worker has picked it up yet
    case Running = 'running';     // connected, the script is executing
    case Finished = 'finished';   // script exited with code 0
    case Failed = 'failed';       // non-zero exit code, or we couldn't connect at all
    case TimedOut = 'timed_out';  // ran longer than the task's timeout and was stopped

    /** Still in progress? (the UI polls while this is true) */
    public function isActive(): bool
    {
        return $this === self::Pending || $this === self::Running;
    }
}
