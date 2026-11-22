<?php

namespace App\Services\Assistant\Tools;

/**
 * How much a tool can change, decided in OUR code per tool (never by Claude):
 *
 *   read         reads data, changes nothing          → runs automatically
 *   change       changes a server, can be redone      → a human approves
 *   destructive  deletes something that can't be undone → a human approves AND types a confirmation
 *
 * This is why tools stay separate instead of one "manage_site {action}" tool: each tool has
 * exactly one risk level, so the approval rule can't depend on an argument Claude picks.
 */
enum ToolRisk: string
{
    case Read = 'read';
    case Change = 'change';
    case Destructive = 'destructive';

    public function needsApproval(): bool
    {
        return $this !== self::Read;
    }
}
