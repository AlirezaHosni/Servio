<?php

namespace App\Services\Claude;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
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

    /**
     * Turn an SDK exception into one of ours.
     *
     * @param  list<string>  $secrets  values to hide if they ever appear in an error text (the API key)
     */
    public static function fromSdk(Throwable $e, array $secrets = []): self
    {
        $hide = fn (string $text) => str_replace(array_filter($secrets), '[redacted]', $text);
        $detail = $hide($e->getMessage());

        // Which server we were talking to: with a custom base URL it's not api.anthropic.com.
        $host = $e instanceof APIException ? $e->request->getUri()->getHost() : 'the Claude API';

        // On a network failure the SDK's own message is EMPTY; the real reason (DNS, TLS
        // certificate, connection refused…) is in the exception it wraps. Dig it out.
        $reason = $hide(self::rootMessage($e));

        return match (true) {
            $e instanceof AuthenticationException => new self('The Anthropic API key was rejected. Check ANTHROPIC_API_KEY in .env.', previous: $e),
            $e instanceof PaymentRequiredException => new self('The Anthropic account has no credits left. Add credits in the Console (Billing).', previous: $e),
            $e instanceof PermissionDeniedException => new self("This API key isn't allowed to do that (or the region isn't supported): {$detail}", previous: $e),
            $e instanceof BadRequestException => new self("Claude rejected the request: {$detail}", previous: $e),
            $e instanceof RateLimitException => new self('Too many requests to Claude right now (rate limit). Try again in a minute.', retryable: true, previous: $e),
            $e instanceof InternalServerException => new self('Claude is overloaded or had an error. Try again shortly.', retryable: true, previous: $e), // includes 529 Overloaded
            $e instanceof APITimeoutException => new self("{$host} took too long to answer.", retryable: true, previous: $e),
            $e instanceof APIConnectionException => self::connectionFailed($host, $reason, $e),
            $e instanceof APIStatusException => new self("Claude request failed ({$e->status}): {$detail}", retryable: ($e->status ?? 0) >= 500, previous: $e),
            default => new self("Claude request failed: {$detail}", previous: $e),
        };
    }

    private static function connectionFailed(string $host, string $reason, Throwable $e): self
    {
        $message = "Couldn't reach {$host}: ".($reason !== '' ? $reason : 'no details');

        // cURL error 60/77: PHP has no CA certificate bundle, so it can't verify ANY https site.
        // Common on Windows/WAMP; tools like curl.exe or Postman bring their own, PHP doesn't.
        // Not retryable: it fails the same way every time until php.ini is fixed.
        if (preg_match('/cURL error (60|77)\b|SSL certificate problem|unable to get local issuer certificate/i', $reason)) {
            return new self($message."\nPHP can't verify https certificates: set curl.cainfo and openssl.cafile in php.ini to a CA bundle (cacert.pem), then restart PHP / Apache / the queue worker.", previous: $e);
        }

        return new self($message, retryable: true, previous: $e);
    }

    /** The innermost non-empty message in the exception chain (the most specific cause). */
    private static function rootMessage(Throwable $e): string
    {
        $message = '';

        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (trim($current->getMessage()) !== '') {
                $message = trim($current->getMessage());
            }
        }

        return $message;
    }
}
