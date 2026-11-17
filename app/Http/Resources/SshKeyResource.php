<?php

namespace App\Http\Resources;

use App\Models\SshKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The private key and passphrase are NOT in this list: they never leave the server.
 *
 * @mixin SshKey
 */
class SshKeyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'public_key' => $this->public_key,
            'fingerprint' => $this->fingerprint,
            'servers_count' => $this->whenCounted('servers'),
            'created_at' => $this->created_at->toDateString(),
        ];
    }
}
