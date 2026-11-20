<?php

namespace App\Models;

use App\Enums\ProvisionStatus;
use App\Enums\ServerStatus;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    // Only what the user may set from a form. status, host key, os_name… are set
    // by our own code (the test job), never by request input.
    protected $fillable = [
        'name',
        'ip_address',
        'ssh_port',
        'ssh_user',
        'ssh_key_id',
    ];

    protected $attributes = [
        'status' => 'new',
    ];

    protected function casts(): array
    {
        return [
            'status' => ServerStatus::class,  // string column ↔ enum
            'provision_status' => ProvisionStatus::class,
            'ssh_port' => 'integer',
            'last_connected_at' => 'datetime',
            'provisioned_at' => 'datetime',
        ];
    }

    /** The latest provisioning run (its log is the task's output). */
    public function provisionTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'provision_task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sshKey(): BelongsTo
    {
        return $this->belongsTo(SshKey::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }
}
