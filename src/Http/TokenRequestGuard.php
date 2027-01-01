<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\ResourceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the resource indicator of a token request (RFC 8707). A code
 * exchange must name this MCP server. A refresh may omit it and then keeps
 * the resource of its grant.
 */
final readonly class TokenRequestGuard
{
    public function __construct(private ResourceContext $context)
    {
    }

    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $resource = $request->input('resource');

        if ($resource === null && $request->input('grant_type') === 'refresh_token') {
            return $next($request);
        }

        if ($resource !== Endpoints::resource()) {
            return response()->json(['error' => 'invalid_target', 'error_description' => 'The resource parameter must name this MCP server.'], 400);
        }

        $this->context->resource = $resource;

        return $next($request);
    }
}
