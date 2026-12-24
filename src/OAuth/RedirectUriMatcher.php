<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Compares a redirect URI with the URIs that a client registered.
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
