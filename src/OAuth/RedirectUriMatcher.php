<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * Compares a redirect URI with the URIs that a client registered.
 *
 * A redirect URI must use HTTPS. Plain HTTP is allowed only on a loopback
 * host, and only for a native client (RFC 9700, section 2.6, and RFC 8252,
 * section 7.3). A client is native only when the module settings list its
 * exact client_id in native_client_ids. This rule applies to the registered
 * URIs and to the requested URI.
 *
 * The match is exact, with one exception from RFC 8252, section 7.3: on an
 * HTTP loopback URI of a native client, the port can change, because native
 * clients listen on an ephemeral port. The scheme, the host, the path and the
 * query stay exact: the comparison uses the raw strings, not the parts that
 * parse_url() gives, because parse_url() changes some characters. The loopback
 * hosts are 127.0.0.1, [::1] and localhost, which Claude Code uses.
 *
 * A URI that contains a raw control character is never allowed.
 */
final class RedirectUriMatcher
{
    /**
     * @param array<string> $registered
     */
    public static function matches(string $requested, array $registered, bool $native): bool
    {
        if (! self::isAllowed($requested, $native)) {
            return false;
        }

        if (in_array($requested, $registered, true)) {
            return true;
        }

        $loopback = self::loopbackParts($requested);

        if ($loopback === null) {
            return false;
        }

        return self::matchesLoopback($loopback, $registered);
    }

    /**
     * True for an absolute HTTPS URI, or an HTTP URI on a loopback host of a
     * native client, without a fragment or a raw control character.
     */
    public static function isAllowed(string $uri, bool $native): bool
    {
        if (preg_match('~[\x00-\x1F\x7F]~', $uri) !== 0) {
            return false;
        }

        $parts = parse_url($uri);

        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['fragment'])) {
            return false;
        }

        return match ($parts['scheme'] ?? null) {
            'https' => true,
            'http' => $native && in_array($parts['host'], self::loopbackHosts(), true),
            default => false,
        };
    }

    /**
     * @param array{string, string} $loopback
     * @param array<string> $registered
     */
    private static function matchesLoopback(array $loopback, array $registered): bool
    {
        foreach ($registered as $uri) {
            if (self::loopbackParts($uri) === $loopback) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function loopbackHosts(): array
    {
        return ['127.0.0.1', '[::1]', 'localhost'];
    }

    /**
     * The host and the raw path and query of an HTTP loopback URI, or null.
     * The URI must be the scheme and the host, an optional port, then the raw
     * path and query, without user information or a fragment. Two loopback
     * URIs that differ only in the port give the same parts.
     *
     * @return array{string, string}|null
     */
    private static function loopbackParts(string $uri): ?array
    {
        $hosts = implode('|', array_map(static fn (string $host): string => preg_quote($host, '~'), self::loopbackHosts()));

        if (preg_match('~\Ahttp://(' . $hosts . ')(?::[0-9]*)?((?:[/?][^#]*)?)\z~', $uri, $match) !== 1) {
            return null;
        }

        return [$match[1], $match[2]];
    }
}
