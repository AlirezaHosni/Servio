<?php

namespace App\Services\Assistant;

use App\Enums\ToolCallStatus;
use App\Models\Conversation;
use App\Models\ToolCall;
use App\Services\Assistant\Tools\RequiresTypedConfirmation;

/**
 * Turns the stored API history into what a PERSON should see.
 *
 * The history is shaped for the API, not for reading:
 *   - "user" messages also carry tool results        → hidden (shown on the tool's card)
 *   - assistant messages carry thinking blocks       → hidden (Claude's scratchpad)
 *   - a tool request is a tool_use block in the text  → becomes a card with its status
 *
 * Same idea as API Resources: an allow-list of what leaves the server, in the shape the
 * page needs. Nothing else from the raw blocks reaches the browser.
 */
class ConversationPresenter
{
    public function __construct(private readonly ToolRegistry $tools) {}

    /** @return array<string, mixed> */
    public function conversation(Conversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title ?: 'New conversation',
            'status' => $conversation->status->value,
            'is_busy' => $conversation->status->isBusy(),
            'last_error' => $conversation->last_error,
            'tokens' => [
                'input' => $conversation->input_tokens + $conversation->cache_read_tokens + $conversation->cache_write_tokens,
                'cached' => $conversation->cache_read_tokens,
                'output' => $conversation->output_tokens,
            ],
            'updated_at' => $conversation->updated_at?->diffForHumans(),
        ];
    }

    /** @return list<array<string, mixed>> chat items, in order */
    public function items(Conversation $conversation): array
    {
        $calls = $conversation->toolCalls()
            ->with(['task:id,server_id,status,exit_code', 'decidedBy:id,name'])
            ->get()
            ->keyBy('tool_use_id');

        $user = $conversation->user;
        $items = [];

        foreach ($conversation->messages()->get(['id', 'role', 'content', 'created_at']) as $message) {
            foreach ($message->content as $index => $block) {
                $type = $block['type'] ?? null;

                if ($type === 'text' && trim($block['text'] ?? '') !== '') {
                    $items[] = [
                        'key' => "m{$message->id}-{$index}",
                        'kind' => $message->role, // user | assistant
                        'text' => $block['text'],
                    ];
                } elseif ($type === 'tool_use' && isset($calls[$block['id']])) {
                    $items[] = $this->toolCard($calls[$block['id']], $user);
                }
                // thinking, tool_result and anything unknown: not shown
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function toolCard(ToolCall $call, $user): array
    {
        $tool = $this->tools->find($call->name);
        $input = $call->input;

        return [
            'key' => "t{$call->id}",
            'kind' => 'tool',
            'id' => $call->id,
            'name' => $call->name,
            'summary' => $tool?->summary($input, $user) ?? $call->name,
            'status' => $call->status->value,
            'needs_decision' => $call->status === ToolCallStatus::PendingApproval,
            'risk' => $tool?->risk()->value,
            // Destructive tools: what the approver must type before Approve works (the domain).
            'confirm_text' => $tool instanceof RequiresTypedConfirmation && $call->status === ToolCallStatus::PendingApproval
                ? $tool->confirmationText($input, $user)
                : null,
            'is_active' => in_array($call->status, [ToolCallStatus::Approved, ToolCallStatus::Running], true),
            // run_command: the script and reason are what the approver must read
            'script' => is_string($input['script'] ?? null) ? $input['script'] : null,
            'reason' => is_string($input['reason'] ?? null) ? $input['reason'] : null,
            'result' => $call->result,
            'is_error' => $call->is_error,
            'decided_by' => $call->decidedBy?->name,
            'decision_note' => $call->decision_note,
            'task' => $call->task ? [
                'id' => $call->task->id,
                'url' => "/servers/{$call->task->server_id}/tasks/{$call->task->id}",
                'status' => $call->task->status->value,
            ] : null,
        ];
    }
}
