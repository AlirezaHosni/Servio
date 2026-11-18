<?php

namespace Tests\Fakes;

use App\Services\Claude\ClaudeException;
use App\Services\Claude\ClaudeGateway;
use App\Services\Claude\ClaudeRequest;
use App\Services\Claude\ClaudeResponse;
use App\Services\Claude\TokenUsage;
use RuntimeException;

/**
 * A scripted Claude for tests: queue the replies, then check what was asked.
 *
 *   $claude = (new FakeClaudeGateway)->replyText('Disk is 81% full.');
 *   $this->app->instance(ClaudeGateway::class, $claude);
 *   … run the code …
 *   $claude->requests[0]->messages  // exactly what Servio sent
 */
class FakeClaudeGateway implements ClaudeGateway
{
    /** @var list<ClaudeRequest> every request received, in order */
    public array $requests = [];

    /** @var list<ClaudeResponse|ClaudeException> */
    private array $queue = [];

    public function send(ClaudeRequest $request): ClaudeResponse
    {
        $this->requests[] = $request;

        $next = array_shift($this->queue)
            ?? throw new RuntimeException('FakeClaudeGateway: no reply queued for request #'.count($this->requests));

        if ($next instanceof ClaudeException) {
            throw $next;
        }

        return $next;
    }

    public function replyText(string $text): static
    {
        return $this->reply([['type' => 'text', 'text' => $text]], 'end_turn');
    }

    /** Claude asks for one tool (optionally with some text before it). */
    public function replyToolUse(string $name, array $input, string $id = 'toolu_fake1', string $text = ''): static
    {
        $content = $text === '' ? [] : [['type' => 'text', 'text' => $text]];
        $content[] = ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];

        return $this->reply($content, 'tool_use');
    }

    /** @param list<array<string, mixed>> $content */
    public function reply(array $content, string $stopReason, ?TokenUsage $usage = null): static
    {
        $this->queue[] = new ClaudeResponse(
            id: 'msg_fake'.(count($this->queue) + 1),
            model: 'claude-opus-5-5',
            content: $content,
            stopReason: $stopReason,
            usage: $usage ?? new TokenUsage(input: 100, output: 20),
        );

        return $this;
    }

    public function fail(ClaudeException $e): static
    {
        $this->queue[] = $e;

        return $this;
    }
}
