<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Site;
use App\Services\Sites\EnvironmentChangedException;
use App\Services\Sites\SiteEnvironment;
use App\Services\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The .env editor (step 4, part C2):
 *   GET /servers/{server}/sites/{site}/environment   the current file (JSON)
 *   PUT /servers/{server}/sites/{site}/environment   replace it (JSON)
 *
 * JSON fetched on demand, NOT Inertia props: Inertia stores a page's props in the browser's
 * history state, so secrets there would stay in the browser's session history. Responses
 * are `Cache-Control: no-store` so no cache keeps them either.
 *
 * These calls talk to the server over SSH DURING the request (a second or two). Normally
 * Servio queues SSH work, but a queued job would have to park the secrets somewhere
 * (cache, database) for the page to pick up, which is worse than a short wait.
 *
 * Never available to the assistant: no tool reads or writes .env files.
 */
class SiteEnvironmentController extends Controller
{
    public function __construct(private readonly SiteEnvironment $environment) {}

    public function show(Server $server, Site $site): JsonResponse
    {
        Gate::authorize('update', $server); // reading secrets = owner only, like changing them

        if ($site->status->isBusy() && $site->status->value !== 'deploying') {
            return $this->json(['message' => 'The site is being created or deleted. Try again when it\'s done.'], 409);
        }

        try {
            $file = $this->environment->read($site);
        } catch (SshException $e) {
            return $this->json(['message' => "Couldn't read the .env: {$e->getMessage()}"], 502);
        }

        return $this->json([
            ...$file,
            // No .env yet: offer .env.example with a fresh APP_KEY as a starting point.
            'suggested' => ! $file['exists'] && $file['example'] !== null ? $this->withAppKey($file['example']) : null,
        ]);
    }

    public function update(Request $request, Server $server, Site $site): JsonResponse
    {
        Gate::authorize('update', $server);

        // A JSON request: a validation failure is answered with 422 + JSON, and nothing is
        // flashed into the session. (env_content is also in dontFlash, in case it ever isn't.)
        $data = $request->validate([
            'env_content' => ['present', 'string', 'max:65536', 'not_regex:/\x00/'],
            'expected_hash' => ['required', 'string', 'regex:/^([0-9a-f]{64}|none)$/'],
        ]);

        if ($site->status->isBusy()) {
            return $this->json(['message' => 'A task is running for this site. Save again when it has finished.'], 409);
        }

        // Windows line endings from the browser's textarea would end up in values ("secret\r").
        $content = str_replace(["\r\n", "\r"], "\n", (string) $data['env_content']);

        try {
            $output = $this->environment->write($site, $content, $data['expected_hash']);
        } catch (EnvironmentChangedException $e) {
            return $this->json(['message' => $e->getMessage()], 409);
        } catch (SshException $e) {
            return $this->json(['message' => $e->getMessage()], 502);
        }

        return $this->json([
            'message' => 'Saved. PHP-FPM was reloaded, so the site uses the new values now.',
            'output' => $output,
            'hash' => hash('sha256', $content), // the new "loaded" version for the next save
        ]);
    }

    /** Laravel's own format: "base64:" + 32 random bytes (AES-256). Only fills an EMPTY APP_KEY=. */
    private function withAppKey(string $example): string
    {
        $key = 'base64:'.base64_encode(random_bytes(32));

        return preg_replace('/^APP_KEY=[ \t]*$/m', 'APP_KEY='.$key, $example, 1) ?? $example;
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }
}
