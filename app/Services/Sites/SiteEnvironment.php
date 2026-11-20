<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Recipes\ProvisionServer;
use App\Recipes\Recipe;
use App\Rules\Domain;
use App\Services\Ssh\RemoteScript;
use App\Services\Ssh\ServerConnector;
use App\Services\Ssh\SshConnection;
use App\Services\Ssh\SshException;
use InvalidArgumentException;

/**
 * Read and write a site's .env file on its server (step 4, part C2).
 *
 * The .env holds the site's secrets (database password, APP_KEY, API keys), so this does
 * NOT use the task system: a task stores its script and its output in Servio's database and
 * shows them on a page. Here the secrets only pass through memory:
 *
 *   read   one short SSH command, the file comes back base64-encoded (exact bytes)
 *   write  the new contents are UPLOADED over SFTP into a root-only folder (never on a
 *          command line, where `ps` would show them), then moved into place by a script
 *
 * The SERVER stays the source of truth: Servio keeps no copy. Edits made on the server by
 * hand are never overwritten by a stale copy, and a leaked Servio database has no .env files.
 */
final class SiteEnvironment
{
    /** The empty-file marker for "there is no .env yet" (sha256 hashes are 64 hex chars). */
    public const MISSING = 'none';

    /** Root-only (700) folder on the server where uploads land before being moved. */
    private const UPLOAD_DIR = '/root/.servio';

    public function __construct(private readonly ServerConnector $connector) {}

    /**
     * @return array{exists: bool, content: string, hash: string, example: ?string}
     *
     * @throws SshException
     */
    public function read(Site $site): array
    {
        $this->assertSafe($site);

        $script = implode("\n", [
            'ENV_FILE='.Recipe::arg($site->path().'/.env'),
            'EXAMPLE='.Recipe::arg($site->path().'/.env.example'),
            // base64 -w0: the exact bytes on one line, nothing can be mangled on the way back.
            // "-" can never be base64, so it means "this file doesn't exist".
            'if [ -f "$ENV_FILE" ]; then printf "ENV:"; base64 -w0 "$ENV_FILE"; echo; else echo "ENV:-"; fi',
            'if [ -f "$EXAMPLE" ]; then printf "EXAMPLE:"; base64 -w0 "$EXAMPLE"; echo; else echo "EXAMPLE:-"; fi',
        ]);

        $output = $this->withConnection($site, fn (SshConnection $ssh) => $ssh->run(RemoteScript::command($script), timeout: 20))->output;

        $env = $this->field($output, 'ENV');
        $example = $this->field($output, 'EXAMPLE');

        return [
            'exists' => $env !== null,
            'content' => $env ?? '',
            // What the editor sends back on save, to detect changes made in the meantime.
            'hash' => $env === null ? self::MISSING : hash('sha256', $env),
            'example' => $example,
        ];
    }

    /**
     * Replace the site's .env, unless it changed since $expectedHash was read.
     * Then re-cache Laravel's config (if it was cached) and reload PHP-FPM, so the new
     * values are used right away.
     *
     * @return string the script's output (no secrets: only status lines and artisan's messages)
     *
     * @throws EnvironmentChangedException
     * @throws SshException
     */
    public function write(Site $site, #[\SensitiveParameter] string $content, string $expectedHash): string
    {
        $this->assertSafe($site);

        if ($expectedHash !== self::MISSING && ! preg_match('/^[0-9a-f]{64}$/', $expectedHash)) {
            throw new InvalidArgumentException('Invalid expected hash.');
        }

        $upload = self::UPLOAD_DIR.'/env-'.bin2hex(random_bytes(8));

        $script = implode("\n", [
            'set -euo pipefail',
            'ENV_FILE='.Recipe::arg($site->path().'/.env'),
            'SITE_DIR='.Recipe::arg($site->path()),
            'SITE_USER='.Recipe::arg(ProvisionServer::SITE_USER),
            'PHP_VERSION='.Recipe::arg($site->php_version),
            'UPLOAD='.Recipe::arg($upload),
            'EXPECTED='.Recipe::arg($expectedHash),
            self::WRITE_SCRIPT,
        ]);

        $result = $this->withConnection($site, function (SshConnection $ssh) use ($content, $upload, $script) {
            // 1. A root-only folder, so the uploaded file is unreadable to others for its whole life.
            $ssh->run('install -d -m 700 '.Recipe::arg(self::UPLOAD_DIR), timeout: 15);
            // 2. The secrets travel over SFTP: never part of a command.
            $ssh->upload($upload, $content);
            // 3. Check, move into place, re-cache.
            return $ssh->run(RemoteScript::command($script), timeout: 60);
        });

        if ($result->exitCode === 3) {
            throw new EnvironmentChangedException;
        }
        if (! $result->successful()) {
            throw new SshException('Saving the .env failed on the server: '.trim($result->output));
        }

        return trim($result->output);
    }

    private const WRITE_SCRIPT = <<<'BASH'
        # The upload is deleted however this script ends (trap … EXIT).
        trap 'rm -f "$UPLOAD"' EXIT

        if [ ! -d "$SITE_DIR" ]; then
            echo "The site folder $SITE_DIR doesn't exist. Run the site's setup again." >&2
            exit 4
        fi

        # Optimistic check: the file must still be what the editor loaded. Otherwise someone
        # changed it in the meantime, and saving would silently overwrite their change.
        if [ -f "$ENV_FILE" ]; then CURRENT="$(sha256sum "$ENV_FILE" | cut -d' ' -f1)"; else CURRENT=none; fi
        if [ "$CURRENT" != "$EXPECTED" ]; then
            echo "changed on the server"
            exit 3
        fi

        # install: copy with owner, group and mode in one step. 600 = only servio (PHP-FPM's
        # user) can read it; not the servio GROUP, which nginx (www-data) is a member of.
        # Then mv inside the same folder: an atomic rename, so PHP never sees a half-written file.
        install -m 600 -o "$SITE_USER" -g "$SITE_USER" "$UPLOAD" "$ENV_FILE.servio-new"
        mv -f "$ENV_FILE.servio-new" "$ENV_FILE"
        echo "Saved $ENV_FILE"

        # Laravel reads .env only when the config isn't cached. If it is (php artisan optimize
        # or config:cache), the cache must be rebuilt or the old values stay in use.
        if [ -f "$SITE_DIR/bootstrap/cache/config.php" ]; then
            cd "$SITE_DIR"
            runuser -u "$SITE_USER" -- php artisan config:cache
        fi

        # Restart PHP-FPM's workers gently, so they pick up the new values.
        systemctl reload "php$PHP_VERSION-fpm"
        echo "Reloaded PHP $PHP_VERSION-FPM"
        BASH;

    /** A base64 line from read()'s output: decoded contents, or null if the file doesn't exist. */
    private function field(string $output, string $name): ?string
    {
        if (! preg_match('/^'.$name.':(.*)$/m', $output, $m) || trim($m[1]) === '-') {
            return null;
        }

        $decoded = base64_decode(trim($m[1]), strict: true);

        if ($decoded === false) {
            throw new SshException("The server sent an unreadable {$name} file.");
        }

        return $decoded;
    }

    /** The domain builds paths in the scripts: check it again, as every recipe does. */
    private function assertSafe(Site $site): void
    {
        if (! preg_match(Domain::PATTERN, $site->domain)) {
            throw new InvalidArgumentException("Invalid domain [{$site->domain}].");
        }
        if (! in_array($site->php_version, ProvisionServer::PHP_VERSIONS, true)) {
            throw new InvalidArgumentException("Unsupported PHP version [{$site->php_version}].");
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(SshConnection): T  $work
     * @return T
     */
    private function withConnection(Site $site, \Closure $work): mixed
    {
        $ssh = $this->connector->connect($site->server);

        try {
            return $work($ssh);
        } finally {
            $ssh->disconnect();
        }
    }
}
