<?php

namespace Tests\Fakes;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A fake HTTP client (PSR-18) for the real SDK: it records the request and returns a
 * canned response, so we can test AnthropicClaudeGateway WITHOUT the network.
 *
 * Tests the layer the FakeClaudeGateway skips: does our gateway build the right JSON and
 * read the API's answer correctly?
 */
class FakeHttpTransport implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param  (\Closure(RequestInterface): \Throwable)|null  $failWith  simulate a network failure
     *                                                                   (DNS, TLS, refused…) instead of answering
     */
    public function __construct(private int $status = 200, private array $body = [], private ?\Closure $failWith = null) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->failWith !== null) {
            throw ($this->failWith)($request);
        }

        return new Response($this->status, ['content-type' => 'application/json', 'request-id' => 'req_fake'], json_encode($this->body));
    }

    /** The JSON body Servio sent, decoded. */
    public function sentJson(int $index = 0): array
    {
        return json_decode((string) $this->requests[$index]->getBody(), true);
    }
}
