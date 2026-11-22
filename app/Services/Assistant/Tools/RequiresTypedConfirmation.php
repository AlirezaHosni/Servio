<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * A destructive tool: the approver must TYPE a text (the site's domain) before Approve works,
 * like the "Delete site" form. One click on a busy approval card is too easy for something
 * that can't be undone. ToolApprovals checks the typed text on the server too.
 */
interface RequiresTypedConfirmation extends RunsAsTask
{
    /** What the approver must type, or null if the input doesn't point at anything. */
    public function confirmationText(array $input, User $user): ?string;
}
