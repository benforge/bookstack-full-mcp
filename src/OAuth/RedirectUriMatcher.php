<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Compares a redirect URI with the URIs that a client registered.
 *
 * A redirect URI must use HTTPS. Plain HTTP is allowed only on a loopback
 * host, for native clients (RFC 9700, section 2.6, and RFC 8252, section
 * 7.3). This rule applies to the registered URIs and to the requested URI.
 *
 * The match is exact, with one exception from RFC 8252, section 7.3: on an
 * HTTP loopback URI, the port can change, because native clients listen on
 * an ephemeral port. The scheme, the host, the path and the query stay exact.
 * The loopback hosts are 127.0.0.1, [::1] and localhost, which Claude Code uses.
 */
final class RedirectUriMatcher
{
    private const array LOOPBACK_HOSTS = ['127.0.0.1', '[::1]', 'localhost'];

    /**
     * @param list<string> $registered
     */
    public static function matches(string $requested, array $registered): bool
    {
        if (!self::isAllowed($requested)) {
            return false;
        }

        if (in_array($requested, $registered, true)) {
            return true;
        }

        $loopback = self::loopbackWithoutPort($requested);

        if ($loopback === null) {
            return false;
        }

        foreach ($registered as $uri) {
            if (self::loopbackWithoutPort($uri) === $loopback) {
                return true;
            }
        }

        return false;
    }

    /**
     * True for an absolute HTTPS URI, or an HTTP URI on a loopback host,
     * without a fragment.
     */
    public static function isAllowed(string $uri): bool
    {
        $parts = parse_url($uri);

        if (!is_array($parts) || !isset($parts['host']) || isset($parts['fragment'])) {
            return false;
        }

        return match ($parts['scheme'] ?? null) {
            'https' => true,
            'http' => in_array($parts['host'], self::LOOPBACK_HOSTS, true),
            default => false,
        };
    }

    /**
     * The URI without its port when it is an HTTP loopback URI, or null.
     */
    private static function loopbackWithoutPort(string $uri): ?string
    {
        $parts = parse_url($uri);

        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'http' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $host = $parts['host'] ?? '';

        if (!in_array($host, self::LOOPBACK_HOSTS, true)) {
            return null;
        }

        return 'http://' . $host . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
