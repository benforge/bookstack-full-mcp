<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the "iss" parameter of RFC 9207 to every authorization response that
 * goes back to the client, for a success and for an error.
 */
final class AppendIssuer
{
    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $location = $response->headers->get('Location');

        if (! $response->isRedirection() || ! is_string($location)) {
            return $response;
        }

        if (! self::hasAuthorizationResult($location)) {
            return $response;
        }

        $separator = str_contains($location, '?') ? '&' : '?';
        $response->headers->set('Location', $location . $separator . http_build_query(['iss' => Endpoints::issuer()]));

        return $response;
    }

    private static function hasAuthorizationResult(string $location): bool
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return isset($query['code']) || isset($query['error']);
    }
}
