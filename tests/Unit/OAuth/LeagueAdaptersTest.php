<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ClientMetadata;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\League\AccessTokenEntity;
use BookStackFullMcp\OAuth\League\AuthCodeGrant;
use BookStackFullMcp\OAuth\League\AuthCodeRepository;
use BookStackFullMcp\OAuth\League\ClientEntity;
use BookStackFullMcp\OAuth\League\OpaqueTokenResponse;
use BookStackFullMcp\OAuth\League\RefreshTokenRepository;
use BookStackFullMcp\OAuth\League\ScopeEntity;
use BookStackFullMcp\OAuth\League\Scopes as LeagueScopes;
use BookStackFullMcp\OAuth\ResourceContext;
use BookStackFullMcp\OAuth\Scopes;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestEvent;
use Psr\Http\Message\ServerRequestInterface;

/*
 * The League classes of the module, without a database: the redirect URI
 * check of the code grant, the user of an access token and the scope names.
 */

function leagueAuthCodeGrant(): AuthCodeGrant
{
    // The redirect URI check does not call the store, which needs the account
    // check of BookStack that the unit tests do not load.
    $store = (new ReflectionClass(GrantStore::class))->newInstanceWithoutConstructor();
    $context = new ResourceContext();

    return new AuthCodeGrant(new AuthCodeRepository($store, $context), new RefreshTokenRepository($store, $context), new DateInterval('PT10M'));
}

/**
 * Runs the redirect URI check of the code grant.
 *
 * @throws OAuthServerException when the grant refuses the redirect URI
 */
function leagueCheckRedirectUri(AuthCodeGrant $grant, ClientEntityInterface $client, string $redirectUri, ?ServerRequestInterface $request = null): void
{
    (new ReflectionMethod($grant, 'validateRedirectUri'))->invoke($grant, $redirectUri, $client, $request ?? new ServerRequest('GET', 'https://bookstack.example.test/mcp-oauth/authorize'));
}

function leagueModuleClient(string $redirectUri, bool $native): ClientEntity
{
    return new ClientEntity(new ClientMetadata('https://client.example.test/client.json', 'Client', [$redirectUri], $native));
}

/**
 * A League client of another class than the one of the module. It has a
 * native property, but only the client class of the module can be native.
 *
 * @param string|list<string> $redirectUri
 */
function leagueOtherClient(string|array $redirectUri): ClientEntityInterface
{
    return new class($redirectUri) implements ClientEntityInterface {
        use ClientTrait;
        use EntityTrait;

        // A property of the same name as the native flag of the module client.
        protected bool $native = true;

        /** @param string|list<string> $redirectUri */
        public function __construct(string|array $redirectUri)
        {
            $this->setIdentifier('https://other.example.test/client.json');
            $this->redirectUri = $redirectUri;
        }
    };
}

it('allows the plain HTTP loopback redirect URI of a module client only when the client is native', function (bool $native): void {
    $check = static fn () => leagueCheckRedirectUri(leagueAuthCodeGrant(), leagueModuleClient('http://127.0.0.1:4000/callback', $native), 'http://127.0.0.1:4000/callback');

    $native ? expect($check)->not->toThrow(OAuthServerException::class) : expect($check)->toThrow(OAuthServerException::class, 'Client authentication failed');
})->with(['native' => true, 'not native' => false]);

it('treats a League client of another class as not native, whatever its properties say', function (): void {
    expect(static fn () => leagueCheckRedirectUri(leagueAuthCodeGrant(), leagueOtherClient(['http://127.0.0.1:4000/callback']), 'http://127.0.0.1:4000/callback'))
        ->toThrow(OAuthServerException::class, 'Client authentication failed');
});

it('compares the redirect URI with the single URI that a League client gives as a string', function (string $redirectUri, bool $allowed): void {
    $check = static fn () => leagueCheckRedirectUri(leagueAuthCodeGrant(), leagueOtherClient('https://other.example.test/callback'), $redirectUri);

    $allowed ? expect($check)->not->toThrow(OAuthServerException::class) : expect($check)->toThrow(OAuthServerException::class, 'Client authentication failed');
})->with([
    'the same URI' => ['https://other.example.test/callback', true],
    'another URI' => ['https://other.example.test/other', false],
]);

it('tells the listeners of the grant about the refused redirect URI, with the request', function (): void {
    $grant = leagueAuthCodeGrant();
    $request = new ServerRequest('GET', 'https://bookstack.example.test/mcp-oauth/authorize?client_id=client');
    $events = [];
    $grant->getEmitter()->subscribeTo(RequestEvent::CLIENT_AUTHENTICATION_FAILED, static function (RequestEvent $event) use (&$events): void {
        $events[] = $event;
    });

    expect(static fn () => leagueCheckRedirectUri($grant, leagueModuleClient('https://client.example.test/callback', false), 'https://client.example.test/other', $request))
        ->toThrow(OAuthServerException::class)
        ->and($events)->toHaveCount(1)
        ->and($events[0]->eventName())->toBe(RequestEvent::CLIENT_AUTHENTICATION_FAILED)
        ->and($events[0]->getRequest())->toBe($request);
});

it('gives an access token a user only when the user identifier is not empty', function (?string $userIdentifier, ?string $expected): void {
    $token = new AccessTokenEntity(leagueModuleClient('https://client.example.test/callback', false), [], $userIdentifier);

    expect($token->getUserIdentifier())->toBe($expected);
})->with([
    'a user' => ['7', '7'],
    'an empty identifier' => ['', null],
    'no identifier' => [null, null],
]);

it('gives the scope names as a list, whatever the keys of the scope entities', function (): void {
    expect(LeagueScopes::names([3 => new ScopeEntity(Scopes::READ), 'write' => new ScopeEntity(Scopes::WRITE)]))->toBe([Scopes::READ, Scopes::WRITE]);
});

it('writes a scope that contains a slash with the same bytes in the body of the token response', function (): void {
    $token = new AccessTokenEntity(leagueModuleClient('https://client.example.test/callback', false), [new ScopeEntity('demo/read')], '7');
    $token->setIdentifier(str_repeat('a', 80));
    $token->setExpiryDateTime(new DateTimeImmutable('+1 hour'));
    $responseType = new OpaqueTokenResponse();
    $responseType->setAccessToken($token);

    expect((string) $responseType->generateHttpResponse(new Response())->getBody())->toContain('"scope":"demo/read"');
});
