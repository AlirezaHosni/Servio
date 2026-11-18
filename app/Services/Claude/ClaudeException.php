<?php

namespace App\Services\Claude;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use RuntimeException;
use Throwable;

/**
 * A Claude request failed, with a message a person can act on.
 *
 * $retryable answers "could the SAME request work if we try again later?":
 *   yes → rate limit, overloaded, server error, network trouble (temporary)
 *   no  → bad key, no credits, invalid request (trying again just fails again)
 * Same idea as ServerUnreachableException for SSH: retry only transient failures.
 */
class ClaudeException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function missingKey(): self
    {
        return new self('ANTHROPIC_API_KEY is not set. Create a key at console.anthropic.com and put it in .env.');
    }

    /** Turn an SDK exception into one of ours. */
    public static function fromSdk(Throwable $e): self
    {
        $detail = $e->getMessage();

        return match (true) {
            $e instanceof AuthenticationException => new self('The Anthropic API key was rejected. Check ANTHROPIC_API_KEY in .env.', previous: $e),
            $e instanceof PaymentRequiredException => new self('The Anthropic account has no credits left. Add credits in the Console (Billing).', previous: $e),
            $e instanceof PermissionDeniedException => new self("This API key isn't allowed to do that (or the region isn't supported): {$detail}", previous: $e),
            $e instanceof BadRequestException => new self("Claude rejected the request: {$detail}", previous: $e),
            $e instanceof RateLimitException => new self('Too many requests to Claude right now (rate limit). Try again in a minute.', retryable: true, previous: $e),
            $e instanceof InternalServerException => new self('Claude is overloaded or had an error. Try again shortly.', retryable: true, previous: $e), // includes 529 Overloaded
            $e instanceof APITimeoutException => new self('Claude took too long to answer.', retryable: true, previous: $e),
            $e instanceof APIConnectionException => new self("Couldn't reach api.anthropic.com (network, VPN or firewall).", retryable: true, previous: $e),
            $e instanceof APIStatusException => new self("Claude request failed ({$e->status}): {$detail}", retryable: ($e->status ?? 0) >= 500, previous: $e),
            default => new self("Claude request failed: {$detail}", previous: $e),
        };
    }
}
