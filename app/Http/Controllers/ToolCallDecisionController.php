<?php

namespace App\Http\Controllers;

use App\Http\Requests\RejectToolCallRequest;
use App\Models\Conversation;
use App\Models\ToolCall;
use App\Services\Assistant\ConfirmationMismatchException;
use App\Services\Assistant\ToolApprovals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Approve or reject a command Claude asked for.
 *
 *   POST /assistant/{conversation}/tool-calls/{toolCall}/approve
 *   POST /assistant/{conversation}/tool-calls/{toolCall}/reject
 *
 * Two checks, two different holes:
 *   - the policy: only the conversation's OWNER may decide (not a teammate)
 *   - scoped bindings (routes/web.php): the tool call must belong to THIS conversation,
 *     or I could approve a call from someone else's chat through my own chat's URL
 */
class ToolCallDecisionController extends Controller
{
    public function __construct(private readonly ToolApprovals $approvals) {}

    public function approve(Request $request, Conversation $conversation, ToolCall $toolCall): RedirectResponse
    {
        Gate::authorize('update', $conversation);

        try {
            $approved = $this->approvals->approve($toolCall, $request->user(), $request->string('confirm_text')->toString() ?: null);
        } catch (ConfirmationMismatchException) {
            Inertia::flash('error', 'Type the domain exactly to approve this. Nothing was run.');

            return back();
        }

        if (! $approved) {
            Inertia::flash('error', 'This command was already approved or rejected.');
        }

        return back();
    }

    public function reject(RejectToolCallRequest $request, Conversation $conversation, ToolCall $toolCall): RedirectResponse
    {
        if (! $this->approvals->reject($toolCall, $request->user(), $request->validated('note'))) {
            Inertia::flash('error', 'This command was already approved or rejected.');
        }

        return back();
    }
}
