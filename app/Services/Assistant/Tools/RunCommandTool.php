<?php

namespace App\Services\Assistant\Tools;

use App\Models\Server;
use App\Models\Task;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\Tasks\TaskRunner;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Run a bash script on a server. ALWAYS needs a human's approval (we can't reliably tell
 * from bash whether a command only reads), then runs as a normal Task.
 */
final class RunCommandTool implements RunsAsTask
{
    public const DEFAULT_TIMEOUT = 300;

    public const MAX_TIMEOUT = 1800;

    public function __construct(private readonly TaskRunner $runner) {}

    public function name(): string
    {
        return 'run_command';
    }

    /**
     * "change", though a script CAN destroy things: we can't tell from bash what it does, so
     * the approver reads the whole script. The specific tools (delete_site…) are the ones that
     * can say "destructive" with certainty.
     */
    public function risk(): ToolRisk
    {
        return ToolRisk::Change;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Run a bash script on one of the user\'s servers, as that server\'s SSH user (often root). '
                .'A human must approve every call before it runs; you then receive the exit code and the last 10 KB of output. '
                .'The script must be non-interactive (no prompts, editors or pagers; use flags like -y and --no-pager). '
                .'Prefer small, read-only diagnostic commands first. Never print secrets (passwords, private keys, .env values).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'server_id' => ['type' => 'integer', 'description' => 'Which server, from list_servers.'],
                    'script' => ['type' => 'string', 'description' => 'The bash script to run.'],
                    'reason' => ['type' => 'string', 'description' => 'One or two sentences for the human approver: why this is needed and what it changes, if anything.'],
                    'timeout_seconds' => ['type' => 'integer', 'description' => 'Stop the script after this many seconds (default 300, max 1800).'],
                ],
                'required' => ['server_id', 'script', 'reason'],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        $validator = Validator::make($input, [
            'server_id' => ['required', 'integer'],
            'script' => ['required', 'string', 'max:65535'],
            'reason' => ['required', 'string', 'max:1000'],
            'timeout_seconds' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_TIMEOUT],
        ]);

        if ($validator->fails()) {
            return 'Invalid input: '.$validator->errors()->first();
        }

        // The same rule as the "Run command" form: only the user's own servers. Checked BEFORE
        // asking a human, so nobody is ever asked to approve something that can't be allowed.
        return $this->server($input, $user) === null
            ? "No server with id {$input['server_id']} among your servers. Use list_servers to see them."
            : null;
    }

    public function summary(array $input, User $user): string
    {
        $server = is_numeric($input['server_id'] ?? null) ? $this->server($input, $user) : null;

        return $server ? "Run a command on {$server->name} as {$server->ssh_user}" : 'Run a command';
    }

    public function createTask(ToolCall $call, User $approver): Task
    {
        $input = $call->input;
        $server = $this->server($input, $call->conversation->user)
            ?? throw new \RuntimeException('The server no longer exists.');

        return $this->runner->create(
            server: $server,
            name: 'AI: '.Str::limit(trim(strtok(trim($input['script']), "\n") ?: 'script'), 60),
            script: $input['script'],
            user: $approver, // who approved = who ran it, in the task history
            timeout: (int) ($input['timeout_seconds'] ?? self::DEFAULT_TIMEOUT),
        );
    }

    public function resultFromTask(Task $task): ToolResult
    {
        // Ran but couldn't finish normally (no connection, timeout): the tool failed.
        // Ran and exited non-zero: a normal result Claude should read.
        return new ToolResult(TaskSummary::for($task), isError: $task->exit_code === null);
    }

    private function server(array $input, User $user): ?Server
    {
        return $user->servers()->find((int) $input['server_id']);
    }
}
