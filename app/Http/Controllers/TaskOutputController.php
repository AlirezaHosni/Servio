<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /servers/{server}/tasks/{task}/output?offset=1234
 *
 * The live log asks: "I already have the first 1234 BYTES, what's new?" and gets only
 * the new part. Re-sending a 2 MB log every second to show 3 new lines would be silly.
 *
 * A plain JSON endpoint, not an Inertia page: it's data for a running page, not a
 * navigation, and the browser URL shouldn't change every second.
 */
class TaskOutputController extends Controller
{
    /** Max bytes per response: a page opened late on a huge log catches up in steps. */
    public const MAX_CHUNK_BYTES = 256 * 1024;

    public function __invoke(Request $request, Server $server, Task $task): JsonResponse
    {
        Gate::authorize('view', $server);

        $output = (string) $task->output; // capped at 5 MB by OutputBuffer

        // Offsets are BYTES. mb_strcut() cuts by bytes but never inside a UTF-8 character
        // (it moves a cut back to a character boundary), so the JSON is always valid UTF-8.
        // First snap the requested offset back to a boundary, so the offset we return is exact
        // even if someone sends one that points into the middle of a character.
        $offset = strlen(mb_strcut($output, 0, max(0, $request->integer('offset')), 'UTF-8'));
        $chunk = mb_strcut($output, $offset, self::MAX_CHUNK_BYTES, 'UTF-8');
        $next = $offset + strlen($chunk);

        return response()->json([
            'chunk' => $chunk,
            'offset' => $next,                       // where the next request continues
            'has_more' => $next < strlen($output),
            'status' => $task->status->value,
            'is_active' => $task->status->isActive(),
            'exit_code' => $task->exit_code,
            'duration' => $task->started_at && $task->finished_at
                ? (int) $task->started_at->diffInSeconds($task->finished_at).'s'
                : null,
        ]);
    }
}
