<?php

namespace App\Services\Tasks;

use App\Models\Task;

/**
 * Collects output chunks and writes them to the task in batches.
 *
 * Why batches: `apt install` can print hundreds of tiny chunks per second. One UPDATE per
 * chunk would hammer MySQL for nothing: the page only polls every ~1s anyway. So we write
 * at most about once per second (or sooner when a lot has piled up).
 *
 * Why a size limit: a runaway command (`yes`, `tail -f`…) would otherwise fill the database.
 * Real tasks almost always print well under 1 MB, so 1 MB is stored in full.
 *
 * Which part to keep when it's too big: the START (what ran) and the END (the error, the
 * "Build failed" line). The middle is what's dropped. How, without breaking the live log:
 *
 *   - the first HEAD_BYTES are written live, as usual
 *   - after that, the live log pauses and we keep only the LAST TAIL_BYTES in memory
 *   - when the command ends, that tail is appended, with a note saying how much was skipped
 *
 * The stored output is APPEND-ONLY: we never rewrite bytes already written. That matters
 * because the browser asks "what's new after byte N?". If we replaced the stored text, its
 * byte N would point somewhere else and the page would show garbage.
 *
 * And UTF-8 safety: SSH chunks are cut at arbitrary BYTES, so a multi-byte character
 * (é = 2 bytes, Persian letters = 2, emoji = 4) can be split across two chunks. MySQL's
 * utf8mb4 column REJECTS half a character ("Incorrect string value: '\xD9'"), which
 * would crash the task. So we only ever write complete characters.
 */
final class OutputBuffer
{
    public const FLUSH_EVERY_SECONDS = 1.0;

    public const FLUSH_AT_BYTES = 64 * 1024;

    /** Written live. */
    public const HEAD_BYTES = 512 * 1024;

    /** Kept from the end and added when the command finishes. */
    public const TAIL_BYTES = 512 * 1024;

    /** Output up to this size is stored complete (plus Servio's short notes). */
    public const MAX_STORED_BYTES = self::HEAD_BYTES + self::TAIL_BYTES;

    /** Head bytes waiting for the next write. */
    private string $pending = '';

    /** Head bytes already written. */
    private int $storedHead = 0;

    /** True once the head is full: from then on, chunks go to $tail. */
    private bool $inTail = false;

    /** The last bytes seen after the head (a bit more than TAIL_BYTES, trimmed in batches). */
    private string $tail = '';

    /** Bytes dropped from the front of $tail: the "omitted" middle. */
    private int $omitted = 0;

    private float $lastFlush;

    public function __construct(private readonly Task $task)
    {
        $this->lastFlush = microtime(true);
    }

    public function add(string $chunk): void
    {
        if ($this->inTail) {
            $this->addToTail($chunk);

            return;
        }

        $room = self::HEAD_BYTES - $this->storedHead - strlen($this->pending);

        if (strlen($chunk) <= $room) {
            $this->pending .= $chunk;

            if (strlen($this->pending) >= self::FLUSH_AT_BYTES
                || microtime(true) - $this->lastFlush >= self::FLUSH_EVERY_SECONDS) {
                $this->write(final: false);
            }

            return;
        }

        // This chunk fills the head. Take what fits, but don't cut a character in half:
        // an unfinished character at the cut moves over to the tail with the rest.
        $this->pending .= substr($chunk, 0, $room);
        $cut = self::completeUtf8Length($this->pending);
        $carry = substr($this->pending, $cut);
        $this->pending = substr($this->pending, 0, $cut);

        $this->pending .= "\n[servio] Output passed ".self::kb(self::HEAD_BYTES).': the live log pauses here.'
            .' The end of the output is added when the command finishes.'."\n";
        $this->write(final: true);

        $this->inTail = true;
        $this->addToTail($carry.substr($chunk, $room));
    }

    /** The command ended: write everything that's left. Safe to call more than once. */
    public function flush(): void
    {
        if (! $this->inTail) {
            $this->write(final: true);

            return;
        }

        $this->trimTail(self::TAIL_BYTES);

        // Trimming cut at a byte, maybe inside a character: skip its leftover continuation
        // bytes (10xxxxxx) so the tail starts on a whole character.
        $skip = 0;
        while ($skip < min(3, strlen($this->tail)) && (ord($this->tail[$skip]) & 0b1100_0000) === 0b1000_0000) {
            $skip++;
        }
        if ($skip > 0) {
            $this->tail = substr($this->tail, $skip);
            $this->omitted += $skip;
        }

        $text = $this->omitted > 0
            ? "\n[servio] … ".self::kb($this->omitted)." of output omitted. The last part follows. …\n".$this->tail
            : $this->tail;

        $this->task->appendOutput(mb_scrub($text, 'UTF-8'));

        $this->tail = '';
        $this->omitted = 0;
    }

    private function addToTail(string $chunk): void
    {
        $this->tail .= $chunk;

        // Trim only when it's TWICE the limit: trimming on every chunk would copy ~512 KB
        // per chunk (substr makes a new string), thousands of times for a chatty command.
        if (strlen($this->tail) > 2 * self::TAIL_BYTES) {
            $this->trimTail(self::TAIL_BYTES);
        }
    }

    private function trimTail(int $keep): void
    {
        $drop = strlen($this->tail) - $keep;

        if ($drop > 0) {
            $this->tail = substr($this->tail, $drop);
            $this->omitted += $drop;
        }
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
            $this->storedHead += strlen($ready);
        }

        $this->lastFlush = microtime(true);
    }

    private static function kb(int $bytes): string
    {
        return number_format((int) ceil($bytes / 1024)).' KB';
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
