<?php

namespace App\Http\Resources;

use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Site
 */
class SiteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'domain' => $this->domain,
            'web_directory' => $this->web_directory,
            'php_version' => $this->php_version,
            'type' => $this->type,
            'status' => $this->status->value,
            'is_busy' => $this->status->isBusy(),
            'path' => $this->path(),
            'web_root' => $this->webRoot(),
            'repository' => $this->repository,
            'branch' => $this->branch,
            'deploy_key' => $this->deploy_key, // public half only: safe to show
            'task' => $this->whenLoaded('task', fn () => $this->task ? [
                'id' => $this->task->id,
                'name' => $this->task->name,
                'status' => $this->task->status->value,
            ] : null),
            'created_at' => $this->created_at?->diffForHumans(),
        ];
    }
}
