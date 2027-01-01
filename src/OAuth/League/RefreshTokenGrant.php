<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use BookStackFullMcp\OAuth\StoredGrant;
use DateInterval;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant as LeagueRefreshTokenGrant;
use League\OAuth2\Server\RequestAccessTokenEvent;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\RequestRefreshTokenEvent;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Rotation of an opaque refresh token.
 *
 * League reads an encrypted refresh token and revokes the old pair after its
 * checks. This grant consumes the stored token first, in the transaction of
 * the token endpoint: concurrent requests with the same token wait for the
 * row lock, then see it as used. The new pair keeps the account, the client,
 * the resource and at most the granted scopes.
 */
final class RefreshTokenGrant extends LeagueRefreshTokenGrant
{
    public function __construct(
        RefreshTokenRepository $refreshTokenRepository,
        private readonly GrantStore $store,
        private readonly ResourceContext $context,
    ) {
        parent::__construct($refreshTokenRepository);
    }

    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL,
    ): ResponseTypeInterface {
        $client = $this->validateClient($request);
        $token = $this->getRequestParameter('refresh_token', $request) ?? throw OAuthServerException::invalidRequest('refresh_token');
        $grant = $this->store->consumeRefreshToken($token, $client->getIdentifier());

        $this->context->bindTo($grant->resource);
        $this->context->authorization = $grant->authorizationId;

        $scopes = $this->rotationScopes($request, $grant);

        $userId = (string) $grant->userId;
        $scopes = $this->scopeRepository->finalizeScopes($scopes, $this->getIdentifier(), $client, $userId);

        $accessToken = $this->issueAccessToken($accessTokenTTL, $client, $userId, $scopes);
        $this->getEmitter()->emit(new RequestAccessTokenEvent(RequestEvent::ACCESS_TOKEN_ISSUED, $request, $accessToken));
        $responseType->setAccessToken($accessToken);

        $refreshToken = $this->issueRefreshToken($accessToken);

        if ($refreshToken !== null) {
            $this->getEmitter()->emit(new RequestRefreshTokenEvent(RequestEvent::REFRESH_TOKEN_ISSUED, $request, $refreshToken));
            $responseType->setRefreshToken($refreshToken);
        }

        return $responseType;
    }

    /** @return array<ScopeEntityInterface> */
    private function rotationScopes(ServerRequestInterface $request, StoredGrant $grant): array
    {
        $scopes = $this->validateScopes($this->getRequestParameter('scope', $request, implode(self::SCOPE_DELIMITER_STRING, $grant->scopes)));

        foreach ($scopes as $scope) {
            if (! $grant->allows($scope->getIdentifier())) {
                throw OAuthServerException::invalidScope($scope->getIdentifier());
            }
        }

        return $scopes;
    }
}
