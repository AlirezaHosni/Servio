<?php

namespace App\Events;

use App\Models\Task;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A task reached its end (finished, failed or timed out).
 *
 * RunTask announces it; whoever cares listens. RunTask doesn't know the assistant exists,
 * and later features (deploy notifications, alerts…) can listen too without touching it.
 */
class TaskFinished
{
    use Dispatchable;

    public function __construct(public Task $task) {}
}
