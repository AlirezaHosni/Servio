<?php

namespace App\Console\Commands;

use App\Services\Claude\AnthropicClaudeGateway;
use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeGateway;
use App\Services\Claude\ClaudeRequest;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * One tiny request to prove the whole chain works: key, network (VPN!), billing, model name.
 *   php artisan servio:claude-ping
 *
 * Costs a few dozen tokens. Run it after setting ANTHROPIC_API_KEY, before debugging the chat.
 */
#[Signature('servio:claude-ping')]
#[Description('Send a tiny test request to Claude to check the API key and connection')]
class ClaudePing extends Command
{
    public function handle(ClaudeGateway $claude): int
    {
        $this->line('Model: <info>'.config('services.anthropic.model').'</info>');

        $endpoint = rtrim((string) config('services.anthropic.base_url'), '/') ?: AnthropicClaudeGateway::DEFAULT_BASE_URL;
        $this->line("Endpoint: <info>{$endpoint}</info>".($endpoint === AnthropicClaudeGateway::DEFAULT_BASE_URL ? '' : ' <comment>(custom)</comment>'));

        $started = microtime(true);

        try {
            $response = $claude->send(new ClaudeRequest(
                messages: [['role' => 'user', 'content' => 'Reply with exactly one word: pong']],
                maxTokens: 20,
                thinking: false, // nothing to think about; keep it tiny and cheap
            ));
        } catch (ClaudeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $seconds = round(microtime(true) - $started, 1);

        $this->line('Reply: <info>'.trim($response->text()).'</info>');
        $this->line("Took {$seconds}s · {$response->usage->input} input + {$response->usage->output} output tokens");
        $this->info('Claude is reachable. ✔');

        return self::SUCCESS;
    }
}
