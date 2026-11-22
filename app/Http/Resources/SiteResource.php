<?php

namespace App\Http\Resources;

use App\Models\Site;
use App\Recipes\IssueCertificate;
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
            'ssl_enabled' => $this->ssl_enabled,
            'url' => ($this->ssl_enabled ? 'https://' : 'http://').$this->domain,
            'can_have_certificate' => IssueCertificate::isPublicDomain($this->domain),
            'certificate_expires_at' => $this->certificate_expires_at?->toFormattedDayDateString(),
            // Extra 1: read from the server on demand (SiteVersions), validated before storing.
            'versions' => [
                'laravel' => $this->laravel_version,
                'php_constraint' => $this->php_constraint,
                'php' => $this->php_runtime_version,
                'checked_at' => $this->versions_checked_at?->diffForHumans(),
            ],
            'task' => $this->whenLoaded('task', fn () => $this->task ? [
                'id' => $this->task->id,
                'name' => $this->task->name,
                'status' => $this->task->status->value,
            ] : null),
            'created_at' => $this->created_at?->diffForHumans(),
        ];
    }
}
