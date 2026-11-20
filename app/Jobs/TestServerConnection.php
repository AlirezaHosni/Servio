<?php

namespace App\Jobs;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Services\Ssh\ServerConnector;
use App\Services\Ssh\SshException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Throwable;

/**
 * Connects to a server over SSH, checks its host key, logs in, and reads the OS
 * (name for people, plus the distro id and version for code).
 *
 * Runs in a queue worker (`php artisan queue:work`), NOT in the web request:
 * SSH can take seconds, and a web request must answer in milliseconds.
 */
#[Tries(1)] // testing is cheap to redo by clicking again; don't retry silently
#[Timeout(120)] // worst case ~100s: 2 connect attempts (~40s each) + login + command. Keep < queue retry_after!
#[FailOnTimeout] // …and marks it failed (→ failed() below runs)
#[DeleteWhenMissingModels] // server deleted while the job waited? just drop the job
#[UniqueFor(180)] // ShouldBeUnique: at most one queued test per server (lock outlives the timeout)
class TestServerConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Only the model's ID is stored in the `jobs` table (SerializesModels, part of Queueable).
     * The worker re-fetches the Server from the DB when it runs, so it sees fresh data.
     */
    public function __construct(public Server $server) {}

    /** One lock per server for ShouldBeUnique. */
    public function uniqueId(): string
    {
        return (string) $this->server->id;
    }

    /** Laravel injects ServerConnector (and its SshConnectionFactory) from the container. */
    public function handle(ServerConnector $connector): void
    {
        // forceFill, not update(): `status` is deliberately NOT in $fillable, and
        // update() would silently ignore it (mass-assignment protection).
        $this->server->forceFill(['status' => ServerStatus::Connecting, 'last_error' => null])->save();

        try {
            $ssh = $connector->connect($this->server);
        } catch (SshException $e) {
            $this->markFailed($e->getMessage());

            return;
        }

        try {
            $os = $ssh->run(self::OS_COMMAND, timeout: 15);

            $this->server->forceFill([
                'status' => ServerStatus::Connected,
                ...self::parseOs($os->output),
                'last_connected_at' => now(),
                'last_error' => null,
            ])->save();
        } catch (SshException $e) {
            $this->markFailed($e->getMessage());
        } finally {
            $ssh->disconnect();
        }
    }

    /**
     * /etc/os-release exists on every modern Linux. Three lines: ID, VERSION_ID, PRETTY_NAME
     *   ubuntu
     *   24.04
     *   Ubuntu 24.04.1 LTS
     * Without the file (very old or unusual systems): one line from uname, e.g. "Linux 5.4.0".
     */
    public const OS_COMMAND = '. /etc/os-release 2>/dev/null && printf \'%s\n%s\n%s\n\' "${ID:-}" "${VERSION_ID:-}" "${PRETTY_NAME:-}" || uname -sr';

    /**
     * Turn the command's output into columns.
     *
     * The output comes from the SERVER, so it's untrusted: the id and version are only kept
     * if they look like what os-release really contains (lowercase id, short version), and
     * the display name is cut to the column's size. Anything odd becomes null ("unknown").
     *
     * @return array{os_name: ?string, os_id: ?string, os_version: ?string}
     */
    public static function parseOs(string $output): array
    {
        $lines = array_map('trim', explode("\n", trim($output)));

        if (count($lines) !== 3) {
            // uname fallback (or something unexpected): only a name for people to read
            return ['os_name' => mb_substr($lines[0] ?? '', 0, 255) ?: null, 'os_id' => null, 'os_version' => null];
        }

        [$id, $version, $name] = $lines;

        return [
            'os_name' => mb_substr($name, 0, 255) ?: null,
            'os_id' => preg_match('/^[a-z0-9._-]{1,32}$/', $id) ? $id : null,
            'os_version' => preg_match('/^[A-Za-z0-9._-]{1,16}$/', $version) ? $version : null,
        ];
    }

    /**
     * Called by Laravel when the job dies unexpectedly (timeout, crash, uncaught exception).
     * Without this, the server would be stuck on "connecting" forever.
     */
    public function failed(?Throwable $e): void
    {
        $this->markFailed($e?->getMessage() ?: 'The connection test crashed or timed out.');
    }

    private function markFailed(string $message): void
    {
        $this->server->forceFill([
            'status' => ServerStatus::Failed,
            'last_error' => $message,
        ])->save();
    }
}
