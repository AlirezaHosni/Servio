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
 * Connects to a server over SSH, checks its host key, logs in, and reads the OS name.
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
            // /etc/os-release exists on every modern Linux; PRETTY_NAME = "Ubuntu 24.04.1 LTS".
            $os = $ssh->run('. /etc/os-release 2>/dev/null && echo "$PRETTY_NAME" || uname -sr', timeout: 15);

            $this->server->forceFill([
                'status' => ServerStatus::Connected,
                'os_name' => trim($os->output) ?: null,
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
