<?php

namespace App\Http\Resources;

use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A task for lists and headers. The script and output are NOT here:
 * - output can be megabytes → it has its own incremental endpoint (TaskOutputController)
 * - the script is only added on the task's own page (later scripts may contain secrets)
 *
 * @mixin Task
 */
class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status->value,
            'is_active' => $this->status->isActive(),
            'exit_code' => $this->exit_code,
            'started_by' => $this->user?->name,
            'created_at' => $this->created_at->diffForHumans(),
            'duration' => $this->started_at && $this->finished_at
                ? (int) $this->started_at->diffInSeconds($this->finished_at).'s'
                : null,
        ];
    }
}
