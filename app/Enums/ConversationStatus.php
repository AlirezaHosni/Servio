<?php

namespace App\Enums;

/**
 * Where a conversation is in the agent loop. Stored, because the loop runs in queued jobs
 * and can pause for minutes (a human approving a command): no PHP process "remembers" it.
 *
 *   idle ──(user sends)──► thinking ──► idle                     Claude answered
 *                             │    └──► awaiting_approval ─(all decided + done)─► thinking
 *                             └──► failed (error / too many rounds) ──(user sends)──► thinking
 */
enum ConversationStatus: string
{
    case Idle = 'idle';                          // waiting for the user's next message
    case Thinking = 'thinking';                  // a job is calling Claude / running free tools
    case AwaitingApproval = 'awaiting_approval'; // paused: a tool call needs a human decision
    case Failed = 'failed';                      // stopped with an error (see last_error)

    /** Is the loop running or paused mid-way? Then the user can't send a new message yet. */
    public function isBusy(): bool
    {
        return $this === self::Thinking || $this === self::AwaitingApproval;
    }
}
