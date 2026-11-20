<?php

namespace App\Models;

use App\Enums\TaskStatus;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
     * The assistant's tool call that started this task, if any (tool_calls.task_id).
     * Tasks from the "Run command" box or (later) UI buttons have none.
     */
    public function toolCall(): HasOne
    {
        return $this->hasOne(ToolCall::class);
    }

    /**
     * Append a chunk of output IN THE DATABASE, without reading or rewriting what's there.
     *
     * The naive way ($task->output .= $chunk; $task->save()) sends the WHOLE log back every
     * time: fine for 1 KB, wasteful for a 1 MB provisioning log written every second.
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

    /**
     * Read PART of the output, by BYTES, without loading the whole column into PHP.
     *
     * The log page asks every second for "what's new after byte N". Loading a 1 MB column
     * just to send back 200 bytes is wasteful; the database can cut the piece itself.
     *
     * Careful: on a text column, SUBSTRING()/substr() count CHARACTERS, not bytes ("س" is 1
     * character but 2 bytes). Our offsets are bytes, so we cast to binary first: then the
     * positions are bytes. (SQL positions start at 1, PHP offsets at 0: hence the + 1.)
     *
     * @return array{bytes: string, total: int} the requested bytes (may end mid-character)
     *                                          and the total output size in bytes
     */
    public function outputSlice(int $from, int $length): array
    {
        $sql = $this->getConnection()->getDriverName() === 'sqlite'
            ? 'SELECT substr(CAST(output AS BLOB), ?, ?) AS bytes, length(CAST(output AS BLOB)) AS total'
            : 'SELECT SUBSTRING(CAST(output AS BINARY), ?, ?) AS bytes, LENGTH(output) AS total';

        $row = $this->getConnection()->selectOne(
            "{$sql} FROM {$this->getTable()} WHERE id = ?",
            [$from + 1, $length, $this->getKey()],
        );

        return ['bytes' => (string) $row?->bytes, 'total' => (int) $row?->total];
    }

    /**
     * The LAST $maxBytes of the output (where errors usually are), as valid UTF-8.
     *
     * @return array{text: string, total: int} total = full output size in bytes
     */
    /**
     * A value a recipe reported on purpose, as a line `SERVIO_<NAME>=value` in its output:
     *
     *   SERVIO_COMMIT=3f2c9e…              ← DeploySite, after the code is updated
     *   SERVIO_DEPLOY_KEY=ssh-ed25519 AAA… ← CreateSite, the public half of the deploy key
     *
     * The LAST such line wins: the recipe prints its own at the very end, after anything a
     * user's deploy script printed, so a script can't fake it by echoing an earlier one.
     * Callers still validate the value: it's text from a server.
     */
    public function marker(string $name): ?string
    {
        $tail = $this->outputTail(64 * 1024)['text'];

        if (! preg_match_all('/^SERVIO_'.preg_quote($name, '/').'=(.*)$/m', $tail, $matches)) {
            return null;
        }

        return trim(end($matches[1])) ?: null;
    }

    public function outputTail(int $maxBytes): array
    {
        $total = $this->outputSlice(0, 0)['total'];
        $bytes = $this->outputSlice(max(0, $total - $maxBytes), $maxBytes)['bytes'];

        // The cut may land inside a character: skip its leftover continuation bytes (10xxxxxx).
        $skip = 0;
        while ($skip < min(3, strlen($bytes)) && (ord($bytes[$skip]) & 0b1100_0000) === 0b1000_0000) {
            $skip++;
        }

        return ['text' => mb_scrub(substr($bytes, $skip), 'UTF-8'), 'total' => $total];
    }
}
