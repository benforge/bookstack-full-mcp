<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * Keeps the cookies of one test host. Path, expiry and domain are ignored.
 */
final class CookieJar
{
    /**
     * @var array<string, string>
     */
    private array $cookies = [];

    /**
     * @param list<string> $setCookieHeaders
     */
    public function store(array $setCookieHeaders): void
    {
        foreach ($setCookieHeaders as $header) {
            $pair = explode(';', $header, 2)[0];
            $parts = explode('=', $pair, 2);

            if (count($parts) === 2) {
                $this->cookies[trim($parts[0])] = trim($parts[1]);
            }
        }
    }

    public function header(): string
    {
        $pairs = [];

        foreach ($this->cookies as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }

        return implode('; ', $pairs);
    }
}
