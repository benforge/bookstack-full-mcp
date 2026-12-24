<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Converts between Laravel and PSR-7 messages with the Guzzle PSR-7 classes
 * that BookStack already ships.
 */
final class Psr
{
    public static function request(Request $request): ServerRequestInterface
    {
        $headers = array_map(static fn (array $values): array => array_values(array_filter($values, is_string(...))), $request->headers->all());

        return (new ServerRequest($request->getMethod(), $request->fullUrl(), $headers, $request->getContent()))
            ->withQueryParams($request->query->all())
            ->withParsedBody($request->request->all());
    }

    public static function newResponse(): ResponseInterface
    {
        return new PsrResponse();
    }

    public static function response(ResponseInterface $response): Response
    {
        return new Response((string) $response->getBody(), $response->getStatusCode(), $response->getHeaders());
    }

    public static function error(OAuthServerException $exception): Response
    {
        return self::response($exception->generateHttpResponse(self::newResponse()));
    }
}
