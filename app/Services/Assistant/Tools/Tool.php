<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Something Claude can ask Servio to do.
 *
 * Claude never runs anything itself: it ASKS (a tool_use block), Servio decides and runs.
 * Two kinds:
 *   - RunsImmediately: reads Servio's own data, no risk → runs right away
 *   - RunsAsTask:      touches a server → waits for a human, then runs as a step 2 Task
 *
 * Which kind a tool is, is decided HERE in our code, never by Claude.
 */
interface Tool
{
    public function name(): string;

    /**
     * read (runs automatically), change (approve) or destructive (approve + typed text).
     * Must agree with the interface: read ⇔ RunsImmediately, destructive ⇒ RequiresTypedConfirmation
     * (a test checks every registered tool).
     */
    public function risk(): ToolRisk;

    /**
     * The definition sent to the API: name, description, input_schema (JSON Schema).
     * The description is what Claude reads to decide when and how to use the tool.
     *
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function definition(): array;

    /**
     * Check the input Claude chose AND that the user may do this (the assistant acts as the
     * user, never with more rights). Return an error message for Claude, or null when OK.
     *
     * @param  array<string, mixed>  $input
     */
    public function validate(array $input, User $user): ?string;

    /**
     * One readable line for the chat and the approval card: "Run a command on test".
     * Specific tools (later: "Change PHP on example.com to 8.3") make approving easier
     * than reading a script.
     *
     * @param  array<string, mixed>  $input  may be invalid: never throw
     */
    public function summary(array $input, User $user): string;
}
