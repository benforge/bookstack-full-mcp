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
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1'];

    /**
     * True when the issuer URL uses HTTPS, or plain HTTP on a loopback host.
     * An issuer in plain HTTP on another host sends the codes and the tokens
     * in clear text.
     */
    public static function isSecureIssuer(mixed $url): bool
    {
        $parts = is_string($url) ? parse_url($url) : false;
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower(trim($parts['host'] ?? '', '[]')) : '';

        if ($host === '') {
            return false;
        }

        return $scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true));
    }

    public static function issuer(): string
    {
        $url = config('app.url');

        if (!is_string($url) || $url === '') {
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
}
