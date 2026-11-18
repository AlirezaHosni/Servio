<?php

namespace App\Models;

use App\Enums\TaskStatus;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One script run on one server: what ran, what it printed, and how it ended.
 */
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'script',
        'timeout',
    ];

    protected $attributes = [
        'status' => 'pending',
        'timeout' => 600,
    ];

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'exit_code' => 'integer',
            'timeout' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Append a chunk of output IN THE DATABASE, without reading or rewriting what's there.
     *
     * The naive way ($task->output .= $chunk; $task->save()) sends the WHOLE log back every
     * time: fine for 1 KB, terrible for a 5 MB provisioning log written every second.
     *
     * The SQL differs per database: that's why there are two versions. MySQL (the app)
     * uses CONCAT(); SQLite (the tests) uses ||. (The SQLite bundled with this PHP is
     * 3.40, older than 3.44 where it learned concat().)
     */
    public function appendOutput(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        $expression = $this->getConnection()->getDriverName() === 'sqlite'
            ? "COALESCE(output, '') || ?"
            : "CONCAT(COALESCE(output, ''), ?)";

        // Bindings (the ?) keep the chunk out of the SQL text: no SQL injection, whatever the
        // server printed.
        $this->getConnection()->update(
            "UPDATE {$this->getTable()} SET output = {$expression}, updated_at = ? WHERE id = ?",
            [$chunk, now(), $this->getKey()],
        );
    }
}
