<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A real domain name: "example.com", "app.example.co.uk", "my-shop.io".
 *
 * Strict on purpose, because the domain ends up in a folder path, a file name and an nginx
 * config. Only lowercase letters, digits, hyphens and dots, so it can't contain spaces,
 * quotes, slashes, `..`, `;` or newlines (nothing that could break out of a path or config).
 *
 * The request lowercases it first (Example.COM → example.com): DNS is case-insensitive,
 * but Linux file names are not, so we store one spelling.
 */
class Domain implements ValidationRule
{
    /**
     *   label  = 1–63 chars, letters/digits/hyphens, not starting or ending with a hyphen
     *   domain = labels joined by dots, ending in a letters-only TLD of 2+ chars
     */
    public const PATTERN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match(self::PATTERN, $value)) {
            $fail('Enter a domain like example.com or app.example.com (no http://, paths or spaces).');
        }
    }
}
