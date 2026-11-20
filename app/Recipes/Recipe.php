<?php

namespace App\Recipes;

/**
 * A recipe writes a bash script from a few CHECKED inputs, so nobody has to type it.
 *
 *     $recipe = new ProvisionServer($server, phpVersion: '8.4');
 *     app(TaskRunner::class)->runRecipe($server, $recipe, $user);
 *
 * Every feature from step 4 on is one recipe, used by BOTH a UI button and (part E) an
 * assistant tool, so the logic exists once.
 *
 * Rules every recipe follows:
 *   - inputs are validated in the constructor (fail early, in PHP, not halfway on a server)
 *   - any value placed in bash goes through arg() (POSIX single quotes), never raw
 *   - safe to run again: check before creating (`id servio || useradd …`), `mkdir -p`, …
 *   - the shared HEADER below makes bash stop at the first error
 */
abstract class Recipe
{
    /**
     * Put on top of every script.
     *
     *   set -e           stop at the first failing command (instead of carrying on broken)
     *   set -u           using an unset variable is an error (a typo can't become "")
     *   set -o pipefail  `a | b` fails if `a` fails (not only if `b` does)
     *   DEBIAN_FRONTEND  apt never stops to ask a question (nobody is there to answer)
     *   NEEDRESTART_MODE Ubuntu 22.04+ asks which services to restart after apt: auto
     */
    private const HEADER = <<<'BASH'
        #!/usr/bin/env bash
        set -euo pipefail
        export DEBIAN_FRONTEND=noninteractive
        export NEEDRESTART_MODE=a


        BASH;

    /** Shown in the task list, e.g. "Provision server (PHP 8.4)". */
    abstract public function name(): string;

    /** The recipe's own bash, without the header. */
    abstract protected function body(): string;

    /** Seconds before the task is stopped. Most recipes are quick; installs override this. */
    public function timeout(): int
    {
        return 600;
    }

    /** The full script that runs on the server. Final: the header can't be skipped. */
    final public function script(): string
    {
        return self::HEADER.$this->body();
    }

    /**
     * A value made safe for bash: wrapped in single quotes, inner quotes escaped.
     *
     *     arg("it's")          →  'it'\''s'
     *     arg('x; rm -rf /')   →  'x; rm -rf /'   (one harmless string, not two commands)
     *     arg('$(reboot)')     →  '$(reboot)'     (single quotes: bash expands NOTHING inside)
     *
     * NOT escapeshellarg(): it quotes for the shell of the machine running PHP. On Windows
     * (WAMP) that's cmd.exe: it uses DOUBLE quotes (bash still runs $(…) inside those) and
     * turns % into a space. Our scripts run in bash on Linux, so we quote for bash, always.
     */
    public static function arg(string|int $value): string
    {
        return "'".str_replace("'", "'\\''", (string) $value)."'";
    }
}
