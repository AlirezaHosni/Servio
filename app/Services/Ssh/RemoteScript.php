<?php

namespace App\Services\Ssh;

/**
 * Turns a bash script (any text) into ONE safe SSH command.
 *
 * The problem: a script is full of characters the shell treats specially
 * (' " $ ` ; | & newlines…). Putting it inside quotes in a command is fragile, and if
 * any part comes from user input it's a COMMAND INJECTION hole.
 *
 * The trick: base64. Its alphabet is only A-Z a-z 0-9 + / =, none of which mean
 * anything to the shell, so the encoded script can't break out of its quotes:
 *
 *     printf '%s' 'IyEvYmluL2Jhc2gK...' | base64 -d | bash -s
 *
 * The server decodes it and pipes the original script, byte for byte, into bash.
 */
final class RemoteScript
{
    public static function command(string $script): string
    {
        return "printf '%s' '".base64_encode(self::normalize($script))."' | base64 -d | bash -s";
    }

    /**
     * Windows line endings (\r\n, e.g. from a textarea in a Windows browser) break bash:
     * every line ends with an invisible \r, so `apt update\r` → "command not found".
     */
    public static function normalize(string $script): string
    {
        return rtrim(str_replace(["\r\n", "\r"], "\n", $script))."\n";
    }
}
