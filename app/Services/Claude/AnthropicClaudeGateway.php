<?php

namespace App\Services\Claude;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Psr\Http\Client\ClientInterface;

/**
 * The real ClaudeGateway: calls the Messages API through the official PHP SDK.
 *
 * Decisions that live HERE (so the rest of Servio doesn't care):
 *   - model, max tokens, timeout and retries come from config/services.php
 *   - prompt caching is always on (see buildCaching())
 *   - SDK objects never leak out: we return plain arrays in the API's JSON shape
 *   - SDK exceptions become ClaudeException with a readable message
 */
class AnthropicClaudeGateway implements ClaudeGateway
{
    private ?Client $client = null;

    /**
     * @param  array{key?: ?string, model: string, max_tokens: int, timeout: float, max_retries: int}  $config
     * @param  ClientInterface|null  $transporter  an HTTP client to use instead of the SDK's own (tests)
     */
    public function __construct(
        private readonly array $config,
        private readonly ?ClientInterface $transporter = null,
    ) {}

    public function send(ClaudeRequest $request): ClaudeResponse
    {
        $params = [
            'model' => $this->config['model'],
            'maxTokens' => $request->maxTokens ?? $this->config['max_tokens'],
            'messages' => $request->messages,
            ...$this->buildCaching($request),
        ];

        if ($request->tools !== []) {
            $params['tools'] = $request->tools;
        }

        if ($request->thinking) {
            // Adaptive: Claude decides how much to think, per request. (The older
            // "budget_tokens" style is rejected by current models.)
            $params['thinking'] = ['type' => 'adaptive'];
        }

        try {
            $message = $this->client()->messages->create(...$params);
        } catch (AnthropicException $e) {
            // Error texts end up in logs and the UI: make sure the key can never be in them.
            throw ClaudeException::fromSdk($e, secrets: [(string) ($this->config['key'] ?? '')]);
        }

        // SDK object → the API's JSON shape (snake_case), exactly what we store and send back.
        return ClaudeResponse::fromArray(json_decode(json_encode($message), true));
    }

    /**
     * Prompt caching: the start of every request (system prompt, tools, older messages) is
     * the same as last time. Marked as cacheable, those tokens are read from Anthropic's
     * cache on the next request at a fraction of the price, and faster.
     *
     *   1. an explicit breakpoint at the end of the system prompt (the part that never changes)
     *   2. the top-level cache_control = automatic caching: the API moves a breakpoint to
     *      the end of the conversation as it grows
     *
     * The cache lives ~5 minutes after its last use; an idle chat simply starts a new one.
     *
     * @return array<string, mixed>
     */
    private function buildCaching(ClaudeRequest $request): array
    {
        if ($request->system === '') {
            return [];
        }

        return [
            'system' => [['type' => 'text', 'text' => $request->system, 'cache_control' => ['type' => 'ephemeral']]],
            'cacheControl' => ['type' => 'ephemeral'],
        ];
    }

    /**
     * Created on first use, not in the constructor: resolving the gateway from the container
     * must not fail just because no key is configured yet (only USING it should).
     */
    private function client(): Client
    {
        $key = (string) ($this->config['key'] ?? '');

        // Always pass the key explicitly. With no key, the SDK would look elsewhere on its own
        // (environment variables, a local `ant` login profile…): on a server that's a surprise.
        if ($key === '') {
            throw ClaudeException::missingKey();
        }

        return $this->client ??= new Client(
            apiKey: $key,
            // Always explicit too: with null, the SDK reads ANTHROPIC_BASE_URL from the process
            // environment by itself, which works until `config:cache` and then silently doesn't.
            baseUrl: self::validBaseUrl((string) ($this->config['base_url'] ?? '')),
            requestOptions: array_filter([
                'timeout' => $this->config['timeout'],
                'maxRetries' => $this->config['max_retries'],
                'transporter' => $this->transporter,
            ], fn ($value) => $value !== null),
        );
    }

    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';

    /**
     * The base URL receives the API key (in a header) and every message, including server
     * output. So: https only, because over plain http anyone on the network path could read
     * the key. Plain http is allowed only to this machine (a local proxy or mock server).
     */
    public static function validBaseUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');

        if ($url === '') {
            return self::DEFAULT_BASE_URL;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));

        if ($host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            throw new ClaudeException("ANTHROPIC_BASE_URL is not a valid URL: {$url}");
        }

        if (isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ClaudeException('ANTHROPIC_BASE_URL must not contain credentials, a query string or a fragment.');
        }

        if ($scheme === 'http' && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new ClaudeException('ANTHROPIC_BASE_URL must use https (the API key is sent to it). Plain http is only allowed for localhost.');
        }

        return $url;
    }
}
