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
