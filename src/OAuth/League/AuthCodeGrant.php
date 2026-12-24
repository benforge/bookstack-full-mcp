<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\RedirectUriMatcher;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant as LeagueAuthCodeGrant;
use League\OAuth2\Server\RequestEvent;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The League code grant, with the redirect URI rule of the module: HTTPS, or
 * plain HTTP on loopback for a native client, then an exact match, or for a
 * native client a loopback URI with another port, localhost included.
 */
final class AuthCodeGrant extends LeagueAuthCodeGrant
{
    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        $registered = $client->getRedirectUri();
        $native = $client instanceof ClientEntity && $client->native;

        if (!RedirectUriMatcher::matches($redirectUri, is_string($registered) ? [$registered] : array_values($registered), $native)) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::CLIENT_AUTHENTICATION_FAILED, $request));

            throw OAuthServerException::invalidClient($request);
        }
    }
}
