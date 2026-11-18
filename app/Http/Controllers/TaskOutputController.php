<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Services\Tasks\OutputBuffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /servers/{server}/tasks/{taskId}/output?offset=1234
 *
 * The live log asks: "I already have the first 1234 BYTES, what's new?" and gets only
 * the new part. Re-sending a 1 MB log every second to show 3 new lines would be silly.
 *
 * A plain JSON endpoint, not an Inertia page: it's data for a running page, not a
 * navigation, and the browser URL shouldn't change every second.
 *
 * This route is called every second while a page is open, so it reads as little as
 * possible: only the task's status columns, and only the requested slice of the output.
 */
class TaskOutputController extends Controller
{
    /** Max bytes per response: a page opened late on a big log catches up in steps. */
    public const MAX_CHUNK_BYTES = 256 * 1024;

    public function __invoke(Request $request, Server $server, int $taskId): JsonResponse
    {
        Gate::authorize('view', $server);

        // No route model binding for the task here, on purpose: binding runs SELECT *,
        // which would load the whole output column on every poll. Going through
        // $server->tasks() keeps the scoping (a task of another server → 404).
        $task = $server->tasks()
            ->select(['id', 'server_id', 'status', 'exit_code', 'started_at', 'finished_at'])
            ->findOrFail($taskId);

        // Offsets are BYTES. Read a few bytes BEFORE the offset too (a UTF-8 character is at
        // most 4 bytes), so an offset pointing inside a character can be snapped back to its start.
        $requested = max(0, $request->integer('offset'));
        $windowStart = max(0, $requested - 3);
        $slice = $task->outputSlice($windowStart, ($requested - $windowStart) + self::MAX_CHUNK_BYTES);
        $bytes = $slice['bytes'];

        // Where the requested offset lands inside our window (clamped to the end of the data),
        // moved back over continuation bytes (10xxxxxx) to the start of its character.
        $start = min($requested, $slice['total']) - $windowStart;
        while ($start > 0 && isset($bytes[$start]) && (ord($bytes[$start]) & 0b1100_0000) === 0b1000_0000) {
            $start--;
        }

        $chunk = substr($bytes, $start, self::MAX_CHUNK_BYTES);
        $offset = $windowStart + $start;

        // If the chunk stops before the end of the output, it may stop inside a character:
        // send only whole characters; the rest comes with the next request.
        if ($offset + strlen($chunk) < $slice['total']) {
            $chunk = substr($chunk, 0, OutputBuffer::completeUtf8Length($chunk));
        }

        $next = $offset + strlen($chunk);

        return response()->json([
            'chunk' => $chunk,
            'offset' => $next,                       // where the next request continues
            'has_more' => $next < $slice['total'],
            'status' => $task->status->value,
            'is_active' => $task->status->isActive(),
            'exit_code' => $task->exit_code,
            'duration' => $task->started_at && $task->finished_at
                ? (int) $task->started_at->diffInSeconds($task->finished_at).'s'
                : null,
        ]);
    }
}
