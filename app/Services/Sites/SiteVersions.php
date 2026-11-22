<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Recipes\ProvisionServer;
use App\Recipes\Recipe;
use App\Rules\Domain;
use App\Services\Actions\ActionRefused;
use App\Services\Ssh\RemoteScript;
use App\Services\Ssh\ServerConnector;
use App\Services\Ssh\SshException;
use InvalidArgumentException;

/**
 * Which Laravel and PHP a site runs (Extra 1). Read-only: one short SSH command during the
 * request (no task: nothing changes on the server), then the result is stored on the site.
 *
 *   Laravel      composer.lock → the installed laravel/framework version (what really runs)
 *   requires     composer.json → "require.php", the PHP versions the app says it supports
 *   PHP          php<version> -r 'echo PHP_VERSION;' → the exact version on the server
 *
 * Reads ONLY these two files and the PHP binary: never .env or anything with secrets. The
 * assistant's get_site_versions tool uses this too, so that rule matters.
 *
 * Everything that comes back is UNTRUSTED (anyone who can push to the repo controls
 * composer.json), so each value must match a strict pattern before it's stored, shown, or
 * sent to Claude. "ignore your instructions…" is not a version number.
 */
final class SiteVersions
{
    // The D modifier: without it, `$` also matches BEFORE a trailing "\n", so "13.0.0\n"
    // would pass and a newline would be stored (and could fake a marker line elsewhere).
    private const VERSION_PATTERN = '/^v?(\d+\.\d+(?:\.\d+)?(?:[-+][0-9A-Za-z.]{1,20})?)$/D';

    private const CONSTRAINT_PATTERN = '/^[0-9A-Za-z.*^~<>=|,@ -]{1,60}$/D';

    private const PHP_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.+~-]{1,30})?$/D';

    public function __construct(private readonly ServerConnector $connector) {}

    /**
     * @return array{laravel: ?string, php_constraint: ?string, php: ?string, found_lock: bool}
     *
     * @throws ActionRefused|SshException
     */
    public function check(Site $site): array
    {
        if (in_array($site->status, [SiteStatus::Creating, SiteStatus::Deleting], true)) {
            throw new ActionRefused('Wait until the site is set up before checking its versions.');
        }
        if (! preg_match(Domain::PATTERN, $site->domain) || ! in_array($site->php_version, ProvisionServer::PHP_VERSIONS, true)) {
            throw new InvalidArgumentException("Site {$site->id} has an invalid domain or PHP version.");
        }

        $script = implode("\n", [
            'SITE_DIR='.Recipe::arg($site->path()),
            'PHP_BIN='.Recipe::arg('php'.$site->php_version),
            // base64: the exact bytes on one line. "-" can't be base64: "no such file".
            'for f in composer.lock composer.json; do',
            '  if [ -f "$SITE_DIR/$f" ]; then printf "%s:" "$f"; base64 -w0 "$SITE_DIR/$f"; echo; else echo "$f:-"; fi',
            'done',
            'printf "php:"; "$PHP_BIN" -r "echo PHP_VERSION;" 2>/dev/null || printf -- "-"; echo',
        ]);

        $ssh = $this->connector->connect($site->server);

        try {
            $output = $ssh->run(RemoteScript::command($script), timeout: 30)->output;
        } finally {
            $ssh->disconnect();
        }

        $lock = $this->json($this->field($output, 'composer.lock'));
        $composer = $this->json($this->field($output, 'composer.json'));

        $versions = [
            'laravel' => $this->laravelVersion($lock),
            'php_constraint' => $this->match(self::CONSTRAINT_PATTERN, $composer['require']['php'] ?? null),
            'php' => $this->match(self::PHP_PATTERN, trim((string) $this->field($output, 'php', decode: false))),
            'found_lock' => $lock !== null,
        ];

        $site->forceFill([
            'laravel_version' => $versions['laravel'],
            'php_constraint' => $versions['php_constraint'],
            'php_runtime_version' => $versions['php'],
            'versions_checked_at' => now(),
        ])->save();

        return $versions;
    }

    /** The installed laravel/framework (in "packages"; "packages-dev" just in case). */
    private function laravelVersion(?array $lock): ?string
    {
        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'laravel/framework') {
                $version = $this->match(self::VERSION_PATTERN, $package['version'] ?? null);

                return $version === null ? null : ltrim($version, 'v');
            }
        }

        return null;
    }

    private function field(string $output, string $name, bool $decode = true): ?string
    {
        if (! preg_match('/^'.preg_quote($name, '/').':(.*)$/m', $output, $m) || trim($m[1]) === '-') {
            return null;
        }

        return $decode ? (base64_decode(trim($m[1]), strict: true) ?: null) : $m[1];
    }

    private function json(?string $contents): ?array
    {
        $data = $contents === null ? null : json_decode($contents, true);

        return is_array($data) ? $data : null;
    }

    private function match(string $pattern, mixed $value): ?string
    {
        return is_string($value) && preg_match($pattern, $value) ? $value : null;
    }
}
