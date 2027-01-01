<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * MCP rules on the authorization request that League does not apply: PKCE
 * with the S256 method only, and the resource indicator of this MCP server
 * (RFC 8707). The guard runs before the client is known, so it answers with
 * an error page and never redirects.
 */
final class AuthorizationRequestGuard
{
    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $challenge = $request->query('code_challenge');

        if (! is_string($challenge) || $challenge === '' || $request->query('code_challenge_method') !== 'S256') {
            return self::refuse('invalid_request', 'PKCE with the S256 method is required.');
        }

        if ($request->query('resource') !== Endpoints::resource()) {
            return self::refuse('invalid_target', 'The resource parameter must name this MCP server.');
        }

        return $next($request);
    }

    private static function refuse(string $error, string $description): Response
    {
        return response()->json(['error' => $error, 'error_description' => $description], 400);
    }
}
