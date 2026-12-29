<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ClientMetadata;
use BookStackFullMcp\OAuth\League\AccessTokenEntity;
use BookStackFullMcp\OAuth\League\ClientEntity;
use BookStackFullMcp\OAuth\League\OpaqueTokenResponse;
use BookStackFullMcp\OAuth\League\RefreshTokenEntity;
use BookStackFullMcp\OAuth\League\ScopeEntity;
use BookStackFullMcp\OAuth\Scopes;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/*
 * The token response of the module, without League's JWT: the opaque
 * identifiers of the tokens, their lifetime and the granted scopes.
 */

function opaqueAccessToken(): AccessTokenEntity
{
    $client = new ClientEntity(new ClientMetadata('https://client.example.test/client.json', 'Client', ['https://client.example.test/callback'], false));
    $token = new AccessTokenEntity($client, [new ScopeEntity(Scopes::READ), new ScopeEntity(Scopes::WRITE)], '7');
    $token->setIdentifier(str_repeat('a', 80));

    return $token;
}

/**
 * Makes the response of a token that expires in one hour, in a second where
 * the request starts and ends, so that its lifetime is exact.
 *
 * @param non-empty-string|null $refreshToken
 */
function opaqueTokenResponse(?string $refreshToken): ResponseInterface
{
    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        $started = time();
        $accessToken = opaqueAccessToken();
        $accessToken->setExpiryDateTime(new DateTimeImmutable('@' . ($started + 3600)));
        $responseType = new OpaqueTokenResponse();
        $responseType->setAccessToken($accessToken);

        if ($refreshToken !== null) {
            $refresh = new RefreshTokenEntity();
            $refresh->setIdentifier($refreshToken);
            $responseType->setRefreshToken($refresh);
        }

        // League passes a new response. Another status proves that the response sets 200.
        $response = $responseType->generateHttpResponse(new Response(500));

        if (time() === $started) {
            return $response;
        }
    }

    throw new RuntimeException('No token response started and ended in the same second.');
}

it('gives the opaque access and refresh tokens, their lifetime and the granted scopes', function (): void {
    $response = opaqueTokenResponse(str_repeat('b', 80));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('pragma'))->toBe('no-cache')
        ->and($response->getHeaderLine('cache-control'))->toBe('no-store')
        ->and($response->getHeaderLine('content-type'))->toBe('application/json; charset=UTF-8')
        ->and((string) $response->getBody())->toBe(json_encode([
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'access_token' => str_repeat('a', 80),
            'scope' => 'mcp:read mcp:write',
            'refresh_token' => str_repeat('b', 80),
        ], JSON_THROW_ON_ERROR));
});

it('gives no refresh token when the grant issues none', function (): void {
    expect(json_decode((string) opaqueTokenResponse(null)->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'access_token' => str_repeat('a', 80),
        'scope' => 'mcp:read mcp:write',
    ]);
});

it('uses the random identifier of the access token as the token itself', function (): void {
    expect(opaqueAccessToken()->toString())->toBe(str_repeat('a', 80));
});
