<?php

namespace App\Http\Resources;

use App\Models\Server;
use App\Recipes\ProvisionServer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Exactly what the browser may know about a server. An explicit allow-list:
 * adding a column to `servers` never leaks it until it's listed here.
 *
 * @mixin Server
 */
class ServerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'ip_address' => $this->ip_address,
            'ssh_port' => $this->ssh_port,
            'ssh_user' => $this->ssh_user,
            'status' => $this->status->value,
            'is_busy' => $this->status->isBusy(),
            'os_name' => $this->os_name,
            'host_key_type' => $this->host_key_type,
            'host_key_fingerprint' => $this->host_key_fingerprint,
            'last_error' => $this->last_error,
            'last_connected_at' => $this->last_connected_at?->diffForHumans(),
            'provision' => [
                'status' => $this->provision_status?->value, // null = never provisioned
                'php_version' => $this->php_version,
                'provisioned_at' => $this->provisioned_at?->diffForHumans(),
                'task_id' => $this->provision_task_id,
                // null = this OS can be provisioned (the button still needs connected + root)
                'unsupported_reason' => ProvisionServer::unsupportedReason($this->resource),
            ],
            // whenLoaded: only included if the controller eager-loaded it (avoids N+1 queries).
            'ssh_key' => $this->whenLoaded('sshKey', fn () => [
                'id' => $this->sshKey->id,
                'name' => $this->sshKey->name,
                'fingerprint' => $this->sshKey->fingerprint,
            ]),
        ];
    }
}
