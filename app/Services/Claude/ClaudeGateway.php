<?php

namespace App\Services\Claude;

/**
 * The ONE place Servio talks to Claude.
 *
 * Same idea as SshConnectionFactory: the app depends on this small interface, not on the
 * SDK. The real implementation calls the Anthropic API; tests bind a fake that returns
 * scripted answers (no API key, no network, no cost, same result every run).
 */
interface ClaudeGateway
{
    /**
     * Send one request to the Messages API and return Claude's reply.
     *
     * @throws ClaudeException when the request fails (bad key, no credits, overloaded…)
     */
    public function send(ClaudeRequest $request): ClaudeResponse;
}
