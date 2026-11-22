<?php

namespace App\Services\Assistant;

use App\Enums\ConversationStatus;
use App\Enums\ToolCallStatus;
use App\Jobs\ContinueConversation;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\Actions\ActionRefused;
use App\Services\Assistant\Tools\RequiresTypedConfirmation;
use App\Services\Assistant\Tools\RunsAsTask;
use App\Services\Tasks\TaskRunner;
use Throwable;

/**
 * The human side of the loop: approve, reject, and "the task finished".
 *
 * Every state change here is ONE conditional UPDATE ("… WHERE status = expected"), and only
 * the caller that actually changed the row continues. Two teammates clicking Approve at the
 * same moment → one task, not two.
 */
class ToolApprovals
{
    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly TaskRunner $runner,
        private readonly ConversationLoop $loop,
    ) {}

    /**
     * @param  string|null  $confirmation  what the approver typed, for destructive tools
     * @return bool false when it was already decided (by someone else, or a double click)
     *
     * @throws ConfirmationMismatchException a destructive tool, and the text doesn't match
     */
    public function approve(ToolCall $call, User $approver, ?string $confirmation = null): bool
    {
        // Checked HERE, not only in the browser: a crafted request can't skip the typing.
        $tool = $this->tools->find($call->name);
        if ($tool instanceof RequiresTypedConfirmation) {
            $expected = $tool->confirmationText($call->input, $call->conversation->user);

            if ($expected === null || $confirmation !== $expected) {
                throw new ConfirmationMismatchException;
            }
        }

        if (! $this->transition($call, from: ToolCallStatus::PendingApproval, to: [
            'status' => ToolCallStatus::Approved->value,
            'decided_by' => $approver->id,
            'decided_at' => now(),
        ])) {
            return false;
        }

        $call->refresh();

        try {
            if (! $tool instanceof RunsAsTask) {
                throw new \LogicException("{$call->name} cannot run as a task.");
            }

            $task = $tool->createTask($call, $approver);
        } catch (Throwable $e) {
            // ActionRefused is an expected answer ("a task is already running"), not a bug.
            if (! $e instanceof ActionRefused) {
                report($e);
            }
            $call->forceFill(['status' => ToolCallStatus::Failed, 'result' => 'Could not start: '.$e->getMessage(), 'is_error' => true])->save();
            $this->resumeIfReady($call->message);

            return true;
        }

        // Link FIRST, then start: when the task finishes, TaskFinished finds this call by task_id.
        $call->forceFill(['status' => ToolCallStatus::Running, 'task_id' => $task->id])->save();
        $this->runner->start($task);

        return true;
    }

    /** @return bool false when it was already decided */
    public function reject(ToolCall $call, User $decider, ?string $note = null): bool
    {
        $note = trim((string) $note);
        $result = 'The user rejected this command, so it was not run.'.($note !== '' ? " Their note: {$note}" : '');

        if (! $this->transition($call, from: ToolCallStatus::PendingApproval, to: [
            'status' => ToolCallStatus::Rejected->value,
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_note' => $note !== '' ? $note : null,
            'result' => $result,
            'is_error' => true,
        ])) {
            return false;
        }

        $this->resumeIfReady($call->refresh()->message);

        return true;
    }

    /** Called (via the TaskFinished event) when ANY task finishes; ignores tasks the assistant didn't start. */
    public function taskFinished(Task $task): void
    {
        $call = ToolCall::where('task_id', $task->id)->where('status', ToolCallStatus::Running->value)->first();

        if ($call === null) {
            return; // a task from the "Run command" form, not from the assistant
        }

        $tool = $this->tools->find($call->name);
        $result = $tool instanceof RunsAsTask ? $tool->resultFromTask($task->fresh()) : null;

        if (! $this->transition($call, from: ToolCallStatus::Running, to: [
            'status' => ToolCallStatus::Completed->value,
            'result' => $result?->content ?? 'Finished.',
            'is_error' => $result?->isError ?? false,
        ])) {
            return;
        }

        $this->resumeIfReady($call->refresh()->message);
    }

    /**
     * When ALL tool calls of a message are resolved: send the results back and continue.
     * Several calls can finish at the same time, so resuming is claimed atomically too.
     */
    private function resumeIfReady(ConversationMessage $assistant): void
    {
        $stillOpen = $assistant->toolCalls()
            ->whereNotIn('status', [ToolCallStatus::Rejected->value, ToolCallStatus::Completed->value, ToolCallStatus::Failed->value])
            ->exists();

        if ($stillOpen) {
            return;
        }

        $claimed = Conversation::whereKey($assistant->conversation_id)
            ->where('status', ConversationStatus::AwaitingApproval->value)
            ->update(['status' => ConversationStatus::Thinking->value, 'updated_at' => now()]);

        if ($claimed === 0) {
            return; // someone else resumed it already
        }

        $conversation = $assistant->conversation;
        $this->loop->appendToolResults($conversation, $assistant);
        ContinueConversation::dispatch($conversation);
    }

    /** UPDATE tool_calls SET … WHERE id = ? AND status = ?  → did WE change it? */
    private function transition(ToolCall $call, ToolCallStatus $from, array $to): bool
    {
        return ToolCall::whereKey($call->getKey())
            ->where('status', $from->value)
            ->update([...$to, 'updated_at' => now()]) === 1;
    }
}
