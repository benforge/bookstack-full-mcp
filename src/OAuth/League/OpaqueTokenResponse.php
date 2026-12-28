<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use Psr\Http\Message\ResponseInterface;

/**
 * The token response with opaque tokens: the random identifiers of the
 * access and refresh tokens, and the granted scope (RFC 6749, section 5.1).
 */
final class OpaqueTokenResponse extends BearerTokenResponse
{
    public function generateHttpResponse(ResponseInterface $response): ResponseInterface
    {
        $parameters = [
            'token_type' => 'Bearer',
            'expires_in' => $this->accessToken->getExpiryDateTime()->getTimestamp() - time(),
            'access_token' => $this->accessToken->getIdentifier(),
            'scope' => implode(' ', Scopes::names($this->accessToken->getScopes())),
        ];

        if (isset($this->refreshToken)) {
            $parameters['refresh_token'] = $this->refreshToken->getIdentifier();
        }

        $response = $response
            ->withStatus(200)
            ->withHeader('pragma', 'no-cache')
            ->withHeader('cache-control', 'no-store')
            ->withHeader('content-type', 'application/json; charset=UTF-8');

        $response->getBody()->write(json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $response;
    }
}
