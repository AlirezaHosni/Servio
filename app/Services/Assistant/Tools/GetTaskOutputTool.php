<?php

namespace App\Services\Assistant\Tools;

use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * Read the status and the end of a task's output (one Claude ran, or any earlier task on the
 * user's servers). Reads Servio's database → no approval needed.
 */
final class GetTaskOutputTool implements RunsImmediately
{
    public function name(): string
    {
        return 'get_task_output';
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Get the status, exit code and the last 10 KB of output of a task (a script run on a server) '
                .'by its id. Useful to check on a long-running task or read an earlier one.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'The task id, e.g. from a run_command result.'],
                ],
                'required' => ['task_id'],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        $validator = Validator::make($input, ['task_id' => ['required', 'integer']]);

        if ($validator->fails()) {
            return 'Invalid input: '.$validator->errors()->first();
        }

        return $this->findForUser((int) $input['task_id'], $user) === null
            ? "No task with id {$input['task_id']} on your servers."   // same answer for "not yours": no hint it exists
            : null;
    }

    public function summary(array $input, User $user): string
    {
        return is_numeric($input['task_id'] ?? null) ? "Read the output of task #{$input['task_id']}" : 'Read a task\'s output';
    }

    public function run(array $input, User $user): ToolResult
    {
        return new ToolResult(TaskSummary::for($this->findForUser((int) $input['task_id'], $user)));
    }

    /** Only tasks on the user's OWN servers: the same rule as the task pages (ServerPolicy). */
    private function findForUser(int $taskId, User $user): ?Task
    {
        return Task::query()
            ->whereKey($taskId)
            ->whereIn('server_id', $user->servers()->select('id'))
            ->first();
    }
}
