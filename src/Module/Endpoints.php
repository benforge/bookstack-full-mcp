<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

use LogicException;

/**
 * Public URLs of the module. The issuer is the BookStack URL. The MCP endpoint
 * is the protected resource. One issuer serves every MCP profile.
 */
final class Endpoints
{
    /**
     * True when the issuer URL uses HTTPS, or plain HTTP on a loopback host.
     * An issuer in plain HTTP on another host sends the codes and the tokens
     * in clear text.
     */
    public static function isSecureIssuer(mixed $url): bool
    {
        if (! is_string($url)) {
            return false;
        }

        $parts = parse_url($url);
        if (! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '') {
            return false;
        }

        return $scheme === 'https' || ($scheme === 'http' && in_array($host, self::loopbackHosts(), true));
    }

    public static function issuer(): string
    {
        $url = config('app.url');

        if (! is_string($url) || $url === '') {
            throw new LogicException('BookStack has no APP_URL.');
        }

        return rtrim($url, '/');
    }

    public static function resource(): string
    {
        return self::issuer() . '/mcp';
    }

    public static function protectedResourceMetadata(): string
    {
        return self::issuer() . '/.well-known/oauth-protected-resource/mcp';
    }

    public static function authorization(): string
    {
        return self::issuer() . '/mcp-oauth/authorize';
    }

    public static function token(): string
    {
        return self::issuer() . '/mcp-oauth/token';
    }

    public static function revocation(): string
    {
        return self::issuer() . '/mcp-oauth/revoke';
    }

    /**
     * @return list<non-empty-string>
     */
    private static function loopbackHosts(): array
    {
        return ['localhost', '127.0.0.1', '::1'];
    }
}
