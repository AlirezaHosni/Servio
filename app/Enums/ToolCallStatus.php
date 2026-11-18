<?php

namespace App\Enums;

/**
 * One action Claude asked for:
 *
 *   pending_approval ──approve──► approved ──► running ──► completed | failed
 *          └─────────reject──────► rejected
 *
 *   tools that need no approval (reading Servio's own data) start at running / completed.
 *
 * The column DEFAULTS to pending_approval: if any code path forgets to set a status, the
 * safe thing happens (it waits for a human) instead of the dangerous one.
 */
enum ToolCallStatus: string
{
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';   // a human said yes; the task is being queued
    case Rejected = 'rejected';   // a human said no (decision_note may say why)
    case Running = 'running';     // the task is running on the server
    case Completed = 'completed'; // finished; result holds what Claude will see
    case Failed = 'failed';       // couldn't run (server gone, task crashed…)

    /** Nothing more will happen to it: its result can be sent back to Claude. */
    public function isResolved(): bool
    {
        return in_array($this, [self::Rejected, self::Completed, self::Failed], true);
    }
}
