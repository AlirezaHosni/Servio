<?php

namespace App\Services\Tasks;

use App\Models\Task;

/**
 * Collects output chunks and writes them to the task in batches.
 *
 * Why: `apt install` can print hundreds of tiny chunks per second. One UPDATE per chunk
 * would hammer MySQL for nothing: the page only polls every ~1-2s anyway. So we write
 * at most about once per second (or sooner when a lot has piled up).
 *
 * Also a safety limit: a runaway command (`yes`, a log tail…) would otherwise fill the
 * database. After MAX_STORED_BYTES we stop storing and say so once.
 *
 * And UTF-8 safety: SSH chunks are cut at arbitrary BYTES, so a multi-byte character
 * (é = 2 bytes, Persian letters = 2, emoji = 4) can be split across two chunks. MySQL's
 * utf8mb4 column REJECTS half a character ("Incorrect string value: '\xD9'"), which
 * would crash the task. So we only ever write complete characters, and hold the
 * unfinished tail back until the next chunk completes it.
 */
final class OutputBuffer
{
    public const FLUSH_EVERY_SECONDS = 1.0;

    public const FLUSH_AT_BYTES = 64 * 1024;

    public const MAX_STORED_BYTES = 5 * 1024 * 1024;

    private string $pending = '';

    private int $stored = 0;

    private bool $truncated = false;

    private float $lastFlush;

    public function __construct(private readonly Task $task)
    {
        $this->lastFlush = microtime(true);
    }

    public function add(string $chunk): void
    {
        if ($this->truncated) {
            return; // over the limit: drop the rest (the command keeps running)
        }

        $room = self::MAX_STORED_BYTES - $this->stored - strlen($this->pending);

        if (strlen($chunk) > $room) {
            $this->pending .= substr($chunk, 0, max(0, $room));
            $this->pending .= "\n[servio] Output exceeded 5 MB; the rest is not stored.\n";
            $this->truncated = true;
            $this->flush();

            return;
        }

        $this->pending .= $chunk;

        if (strlen($this->pending) >= self::FLUSH_AT_BYTES
            || microtime(true) - $this->lastFlush >= self::FLUSH_EVERY_SECONDS) {
            $this->write(final: false);
        }
    }

    /** Write EVERYTHING pending. Called once more when the command has ended. */
    public function flush(): void
    {
        $this->write(final: true);
    }

    private function write(bool $final): void
    {
        // Mid-stream: keep an unfinished character for the next chunk.
        // At the end: nothing more is coming, so write it all (scrub fixes any leftover).
        $cut = $final ? strlen($this->pending) : self::completeUtf8Length($this->pending);
        $ready = substr($this->pending, 0, $cut);
        $this->pending = substr($this->pending, $cut);

        if ($ready !== '') {
            // Bytes that are not valid UTF-8 at all (binary output, other encodings)
            // become "?" instead of crashing the UPDATE.
            $this->task->appendOutput(mb_scrub($ready, 'UTF-8'));
            $this->stored += strlen($ready);
        }

        $this->lastFlush = microtime(true);
    }

    /**
     * How many bytes at the start of $bytes form COMPLETE UTF-8 characters.
     *
     * UTF-8 recap: ASCII = 0xxxxxxx (1 byte). A multi-byte character starts with a lead
     * byte that says its length (110xxxxx = 2, 1110xxxx = 3, 11110xxx = 4), followed by
     * continuation bytes 10xxxxxx. So: walk back over continuation bytes to the lead
     * byte of the LAST character and check if all its bytes are there.
     */
    public static function completeUtf8Length(string $bytes): int
    {
        $length = strlen($bytes);

        for ($back = 1; $back <= min(4, $length); $back++) {
            $byte = ord($bytes[$length - $back]);

            if (($byte & 0b1100_0000) === 0b1000_0000) {
                continue; // continuation byte: keep walking back
            }

            $needed = match (true) {
                $byte >= 0b1111_0000 => 4,
                $byte >= 0b1110_0000 => 3,
                $byte >= 0b1100_0000 => 2,
                default => 1, // ASCII
            };

            return $needed > $back ? $length - $back : $length;
        }

        return $length; // only continuation bytes: invalid anyway, mb_scrub will handle it
    }
}
