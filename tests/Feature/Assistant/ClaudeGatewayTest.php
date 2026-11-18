<?php

namespace Tests\Feature\Assistant;

use App\Services\Claude\AnthropicClaudeGateway;
use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeGateway;
use App\Services\Claude\ClaudeRequest;
use Tests\Fakes\FakeClaudeGateway;
use Tests\Fakes\FakeHttpTransport;
use Tests\TestCase;

/**
 * The real gateway + the real SDK, with only the network replaced.
 */
class ClaudeGatewayTest extends TestCase
{
    private const CONFIG = [
        'key' => 'sk-ant-test',
        'model' => 'claude-opus-5-5',
        'max_tokens' => 16000,
        'timeout' => 30.0,
        'max_retries' => 0, // tests must not sleep through the SDK's retry backoff
    ];

    private function okBody(): array
    {
        return [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => 'Check disk first.', 'signature' => 'sig123'],
                ['type' => 'text', 'text' => 'Let me check the disk.'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'run_command', 'input' => ['server_id' => 4, 'script' => 'df -h']],
            ],
            'stop_reason' => 'tool_use', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 120, 'output_tokens' => 40, 'cache_read_input_tokens' => 900, 'cache_creation_input_tokens' => 0],
        ];
    }

    public function test_it_sends_the_request_in_the_api_shape_with_caching_and_thinking(): void
    {
        $http = new FakeHttpTransport(body: $this->okBody());

        (new AnthropicClaudeGateway(self::CONFIG, $http))->send(new ClaudeRequest(
            messages: [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Why is the disk full?']]]],
            system: 'You are the Servio assistant.',
            tools: [['name' => 'list_servers', 'description' => 'List servers', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass]]],
        ));

        $sent = $http->sentJson();
        $this->assertSame('claude-opus-5-5', $sent['model']);
        $this->assertSame(16000, $sent['max_tokens']);
        $this->assertSame(['type' => 'adaptive'], $sent['thinking']);
        $this->assertSame('list_servers', $sent['tools'][0]['name']);
        // caching: a breakpoint on the system prompt + automatic caching for the conversation
        $this->assertSame(['type' => 'ephemeral'], $sent['system'][0]['cache_control']);
        $this->assertSame(['type' => 'ephemeral'], $sent['cache_control']);
        // the key goes in a header (this SDK version: Authorization: Bearer …), never in the body or URL
        $this->assertSame('Bearer sk-ant-test', $http->requests[0]->getHeaderLine('Authorization'));
        $this->assertStringNotContainsString('sk-ant-test', (string) $http->requests[0]->getBody());
        $this->assertStringNotContainsString('sk-ant-test', (string) $http->requests[0]->getUri());
    }

    public function test_it_returns_plain_arrays_in_the_api_shape(): void
    {
        $response = (new AnthropicClaudeGateway(self::CONFIG, new FakeHttpTransport(body: $this->okBody())))
            ->send(new ClaudeRequest(messages: [['role' => 'user', 'content' => 'hi']]));

        $this->assertSame('tool_use', $response->stopReason);
        $this->assertSame('Let me check the disk.', $response->text());            // thinking not included
        $this->assertSame('sig123', $response->content[0]['signature']);            // kept: must be sent back
        $this->assertSame('toolu_1', $response->toolUses()[0]['id']);
        $this->assertSame(['server_id' => 4, 'script' => 'df -h'], $response->toolUses()[0]['input']);
        $this->assertSame(900, $response->usage->cacheRead);
    }

    public function test_an_empty_tool_input_goes_back_as_a_json_object(): void
    {
        // PHP decodes {} to [] and would encode it back as []. The API requires an object.
        $http = new FakeHttpTransport(body: $this->okBody());

        (new AnthropicClaudeGateway(self::CONFIG, $http))->send(new ClaudeRequest(messages: [
            ['role' => 'user', 'content' => 'List my servers'],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_0', 'name' => 'list_servers', 'input' => []]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_0', 'content' => 'test (connected)']]],
        ]));

        $this->assertStringContainsString('"input":{}', (string) $http->requests[0]->getBody());
    }

    public function test_a_missing_key_fails_clearly_without_any_request(): void
    {
        $http = new FakeHttpTransport(body: $this->okBody());

        try {
            (new AnthropicClaudeGateway([...self::CONFIG, 'key' => ''], $http))->send(new ClaudeRequest(messages: []));
            $this->fail('Expected a ClaudeException');
        } catch (ClaudeException $e) {
            $this->assertStringContainsString('ANTHROPIC_API_KEY is not set', $e->getMessage());
        }

        $this->assertCount(0, $http->requests);
    }

    public function test_a_rejected_key_is_not_retryable(): void
    {
        $http = new FakeHttpTransport(401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]);

        try {
            (new AnthropicClaudeGateway(self::CONFIG, $http))->send(new ClaudeRequest(messages: [['role' => 'user', 'content' => 'hi']]));
            $this->fail('Expected a ClaudeException');
        } catch (ClaudeException $e) {
            $this->assertStringContainsString('API key was rejected', $e->getMessage());
            $this->assertFalse($e->retryable);
        }
    }

    public function test_an_overloaded_api_is_retryable(): void
    {
        $http = new FakeHttpTransport(529, ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]);

        try {
            (new AnthropicClaudeGateway(self::CONFIG, $http))->send(new ClaudeRequest(messages: [['role' => 'user', 'content' => 'hi']]));
            $this->fail('Expected a ClaudeException');
        } catch (ClaudeException $e) {
            $this->assertTrue($e->retryable);
        }
    }

    public function test_the_container_gives_the_real_gateway(): void
    {
        $this->assertInstanceOf(AnthropicClaudeGateway::class, $this->app->make(ClaudeGateway::class));
    }

    public function test_ping_command_reports_the_reply(): void
    {
        $claude = (new FakeClaudeGateway)->replyText('pong');
        $this->app->instance(ClaudeGateway::class, $claude);

        $this->artisan('servio:claude-ping')
            ->expectsOutputToContain('Reply: pong')
            ->expectsOutputToContain('Claude is reachable')
            ->assertSuccessful();

        $this->assertFalse($claude->requests[0]->thinking);
        $this->assertSame(20, $claude->requests[0]->maxTokens);
    }

    public function test_ping_command_shows_the_error(): void
    {
        $this->app->instance(ClaudeGateway::class, (new FakeClaudeGateway)->fail(ClaudeException::missingKey()));

        $this->artisan('servio:claude-ping')
            ->expectsOutputToContain('ANTHROPIC_API_KEY is not set')
            ->assertFailed();
    }
}
