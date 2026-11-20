<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One deploy of a site: which branch, which commit ended up live, who started it, and
 * the task that did the work (its live log).
 */
class Deployment extends Model
{
    // Nothing is mass assignable: every column is set by our own code.
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status' => DeploymentStatus::class,
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
