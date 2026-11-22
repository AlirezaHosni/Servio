<?php

namespace App\Services\Assistant\Tools;

use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Services\Actions\ServerActions;
use Illuminate\Support\Facades\Validator;

/**
 * Shared parts of the part E tools that start a task through ServerActions (the same code the
 * buttons use): finding the user's own server or site, the "reason" field, and the result.
 *
 * Finding is always scoped to the user's servers: the assistant acts AS the user, never with
 * more rights. A record that exists but isn't theirs gets the same answer as one that
 * doesn't exist, so the tool can't be used to probe for ids.
 */
abstract class ServerTaskTool implements RunsAsTask
{
    public function __construct(protected readonly ServerActions $actions) {}

    public function risk(): ToolRisk
    {
        return ToolRisk::Change;
    }

    public function resultFromTask(Task $task): ToolResult
    {
        // Couldn't finish normally (no connection, timeout): the tool failed. Exited non-zero:
        // a result Claude should read (the log says which step stopped).
        return new ToolResult(TaskSummary::for($task), isError: $task->exit_code === null);
    }

    /** @return array<string, mixed> JSON Schema for the "reason" every change tool asks for */
    protected static function reasonProperty(): array
    {
        return ['type' => 'string', 'description' => 'One or two sentences for the human approver: why this is needed.'];
    }

    /** @param array<string, mixed> $rules */
    protected function invalid(array $input, array $rules): ?string
    {
        $validator = Validator::make($input, [...$rules, 'reason' => ['required', 'string', 'max:1000']]);

        return $validator->fails() ? 'Invalid input: '.$validator->errors()->first() : null;
    }

    protected function server(mixed $id, User $user): ?Server
    {
        return is_numeric($id) ? $user->servers()->find((int) $id) : null;
    }

    protected function site(mixed $id, User $user): ?Site
    {
        return is_numeric($id)
            ? Site::query()->whereKey((int) $id)->whereIn('server_id', $user->servers()->select('id'))->with('server')->first()
            : null;
    }

    protected function siteOrFail(array $input, User $user): Site
    {
        return $this->site($input['site_id'] ?? null, $user) ?? throw new \RuntimeException('The site no longer exists.');
    }

    protected static function noSite(mixed $id): string
    {
        return "No site with id {$id} on your servers. Use list_sites to see them.";
    }
}
