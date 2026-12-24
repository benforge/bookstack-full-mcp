<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Client;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;
use BookStackFullMcp\Tests\Http\Support\TokenSet;

/**
 * Changes the stored state of a grant, as time or another resource would.
 */
function httpGrantState(string ...$arguments): void
{
    Script::run('grant-state.php', [Fixtures::get()->instancePath(), ...array_values($arguments)]);
}

/**
 * @param list<HttpResponse> $responses
 *
 * @return list<int>
 */
function httpStatuses(array $responses): array
{
    $statuses = array_map(static fn (HttpResponse $response): int => $response->status, $responses);
    sort($statuses);

    return $statuses;
}

function httpCreatePageCall(string $token, string $name): HttpResponse
{
    return Mcp::callTool($token, 'bookstack_pages_create', [
        'book_id' => Fixtures::get()->bookId(),
        'name' => $name,
        'html' => '<p>Created by the HTTP checks.</p>',
    ]);
}

it('issues opaque tokens and stores only their SHA-256 fingerprints', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    foreach (['access' => $tokens->accessToken, 'refresh' => $tokens->refreshToken] as $kind => $token) {
        $table = 'full_mcp_' . $kind . '_tokens';

        expect($token)->not->toContain('.')
            ->and(strlen($token))->toBeGreaterThanOrEqual(43)
            ->and(Database::rows($table, ['fingerprint' => hash('sha256', $token)]))->toHaveCount(1)
            ->and(Database::dump($table))->not->toContain($token);
    }
});

it('exchanges the code once, and only with the PKCE verifier', function (): void {
    $code = OAuth::code('writer', OAuth::READ);

    $wrong = OAuth::exchange($code['code'], OAuth::pkce()['verifier']);
    $missing = OAuth::exchange($code['code'], '', ['code_verifier' => '']);
    $first = OAuth::exchange($code['code'], $code['verifier']);
    $second = OAuth::exchange($code['code'], $code['verifier']);

    expect($wrong->status)->toBe(400)
        ->and(Json::get($wrong->json(), 'error'))->toBe('invalid_grant')
        ->and($missing->status)->toBe(400)
        ->and($first->status)->toBe(200)
        ->and(Json::get($first->json(), 'token_type'))->toBe('Bearer')
        ->and(Json::get($first->json(), 'scope'))->toBe(OAuth::READ)
        ->and($second->status)->toBe(400)
        ->and(Json::get($second->json(), 'error'))->toBe('invalid_grant');
});

it('accepts only one of several concurrent exchanges of the same code', function (): void {
    $code = OAuth::code('writer', OAuth::READ);
    $responses = OAuth::race(OAuth::exchangeFields($code['code'], $code['verifier']), 6);
    $winners = array_values(array_filter($responses, static fn (HttpResponse $response): bool => $response->status === 200));

    expect(httpStatuses($responses))->toBe([200, 400, 400, 400, 400, 400])
        ->and(Mcp::initialize(TokenSet::from($winners[0]->json())->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

it('refuses an expired code', function (): void {
    $code = OAuth::code('second', OAuth::READ);
    httpGrantState('expire-codes', (string) Fixtures::get()->userId('second'));

    $response = OAuth::exchange($code['code'], $code['verifier']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBe('invalid_grant');
});

it('refuses a token request for another resource than the code', function (): void {
    $code = OAuth::code('writer', OAuth::READ);

    $response = OAuth::exchange($code['code'], $code['verifier'], ['resource' => 'https://other.example.test/mcp']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBeIn(['invalid_grant', 'invalid_target']);
});

it('rotates the refresh token, keeps the scopes and refuses the old pair', function (): void {
    $tokens = OAuth::issue('writer', OAuth::WRITE);

    $first = OAuth::refresh($tokens->refreshToken);
    $rotated = TokenSet::from($first->json());
    $callAfterRotation = Mcp::initialize($rotated->accessToken, Mcp::CURRENT)->status;
    $second = OAuth::refresh($rotated->refreshToken);
    $next = TokenSet::from($second->json());

    expect($first->status)->toBe(200)
        ->and($rotated->scope)->toBe(OAuth::WRITE)
        ->and($rotated->refreshToken)->not->toBe($tokens->refreshToken)
        ->and($rotated->accessToken)->not->toBe($tokens->accessToken)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and($callAfterRotation)->toBe(200)
        ->and($second->status)->toBe(200)
        ->and($next->scope)->toBe(OAuth::WRITE)
        ->and(Mcp::initialize($rotated->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and(Mcp::initialize($next->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

/**
 * The tokens of the authorization are no longer usable: the client must ask
 * for consent again.
 */
function expectRevokedAuthorization(TokenSet $tokens, ?Client $client = null): void
{
    $refresh = OAuth::refresh($tokens->refreshToken, $client === null ? [] : ['client_id' => $client->id]);

    expect(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and($refresh->status)->toBe(400)
        ->and(Json::get($refresh->json(), 'error'))->toBe('invalid_grant');
}

/**
 * The tokens of the authorization still work. Returns the rotated tokens.
 */
function expectUsableAuthorization(TokenSet $tokens, ?Client $client = null): TokenSet
{
    $call = Mcp::initialize($tokens->accessToken, Mcp::CURRENT);
    $refresh = OAuth::refresh($tokens->refreshToken, $client === null ? [] : ['client_id' => $client->id]);

    expect($call->status)->toBe(200)
        ->and($refresh->status)->toBe(200);

    return TokenSet::from($refresh->json());
}

it('revokes the authorization when a replaced refresh token comes back, and keeps the other authorizations', function (): void {
    $replaced = OAuth::issue('writer', OAuth::WRITE);
    $otherAuthorization = OAuth::issue('writer', OAuth::WRITE);
    $otherAccount = OAuth::issue('second', OAuth::READ);
    $active = TokenSet::from(OAuth::refresh($replaced->refreshToken)->json());

    $replay = OAuth::refresh($replaced->refreshToken);

    expect($replay->status)->toBe(400)
        ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant')
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $active->refreshToken), 'revoked' => 1]))->toHaveCount(1)
        ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $active->accessToken), 'revoked' => 1]))->toHaveCount(1);
    expectRevokedAuthorization($active);
    expectUsableAuthorization($otherAuthorization);
    expectUsableAuthorization($otherAccount);

    // A new consent gives a new authorization that works.
    expectUsableAuthorization(OAuth::issue('writer', OAuth::WRITE));
});

it('keeps the authorization when another client presents its replaced refresh token', function (): void {
    $replaced = OAuth::issue('writer', OAuth::READ);
    $active = TokenSet::from(OAuth::refresh($replaced->refreshToken)->json());

    $replay = OAuth::refresh($replaced->refreshToken, ['client_id' => Fixtures::get()->preregisteredClient()->id]);

    expect($replay->status)->toBe(400)
        ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant');
    expectUsableAuthorization($active);
});

it('rotates a refresh token once when several requests use it at the same time, then revokes the authorization', function (): void {
    $tokens = OAuth::issue('writer', OAuth::WRITE);
    $otherAuthorization = OAuth::issue('writer', OAuth::WRITE);
    $responses = OAuth::race(OAuth::refreshFields($tokens->refreshToken), 6);
    $winners = array_values(array_filter($responses, static fn (HttpResponse $response): bool => $response->status === 200));
    $rotated = TokenSet::from($winners[0]->json());

    // The requests after the first one present a replaced refresh token.
    expect(httpStatuses($responses))->toBe([200, 400, 400, 400, 400, 400])
        ->and($rotated->scope)->toBe(OAuth::WRITE)
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $rotated->refreshToken), 'revoked' => 1]))->toHaveCount(1);
    expectRevokedAuthorization($rotated);
    expectUsableAuthorization($otherAuthorization);
});

it('leaves no usable token when a replay and the rotation of the active refresh token run at the same time', function (): void {
    $otherAuthorization = OAuth::issue('writer', OAuth::READ);
    $request = static fn (string $token): array => ['POST', OAuth::endpoint('token_endpoint'), ['Accept' => 'application/json'], OAuth::refreshFields($token)];

    for ($round = 0; $round < 3; ++$round) {
        $replaced = OAuth::issue('writer', OAuth::READ);
        $active = TokenSet::from(OAuth::refresh($replaced->refreshToken)->json());

        [$replay, $rotation] = Http::parallel([$request($replaced->refreshToken), $request($active->refreshToken)]);

        expect($replay->status)->toBe(400)
            ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant')
            ->and($rotation->status)->toBeIn([200, 400]);
        expectRevokedAuthorization($active);

        if ($rotation->status === 200) {
            expectRevokedAuthorization(TokenSet::from($rotation->json()));
        }
    }

    expectUsableAuthorization($otherAuthorization);
});

it('keeps at most the granted scopes on refresh', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    $widened = OAuth::refresh($tokens->refreshToken, ['scope' => OAuth::WRITE]);
    $refreshed = TokenSet::from(OAuth::refresh($tokens->refreshToken)->json());
    $write = httpCreatePageCall($refreshed->accessToken, 'Refused after refresh');

    expect($widened->status)->toBe(400)
        ->and(Json::get($widened->json(), 'error'))->toBe('invalid_scope')
        ->and($refreshed->scope)->toBe(OAuth::READ)
        ->and($write->status)->toBe(403);
});

it('refuses a refresh for another resource than the one of the grant', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    $response = OAuth::refresh($tokens->refreshToken, ['resource' => 'https://other.example.test/mcp']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBeIn(['invalid_grant', 'invalid_target'])
        ->and(OAuth::refresh($tokens->refreshToken)->status)->toBe(200);
});

it('refuses an expired access token and an expired refresh token', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    httpGrantState('expire', 'access', $tokens->accessToken);
    httpGrantState('expire', 'refresh', $tokens->refreshToken);

    $call = Mcp::initialize($tokens->accessToken, Mcp::CURRENT);
    $refresh = OAuth::refresh($tokens->refreshToken);

    expect($call->status)->toBe(401)
        ->and($call->header('WWW-Authenticate'))->toContain('error="invalid_token"')
        ->and($refresh->status)->toBe(400)
        ->and(Json::get($refresh->json(), 'error'))->toBe('invalid_grant');
});

it('refuses on the MCP endpoint a token bound to another resource', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);
    httpGrantState('rebind', $tokens->accessToken, 'https://other.example.test/mcp');

    $response = Mcp::initialize($tokens->accessToken, Mcp::CURRENT);

    expect($response->status)->toBe(401)
        ->and($response->header('WWW-Authenticate'))->toContain('error="invalid_token"');
});

it('refuses a revoked access token on the MCP endpoint', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    expect(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(200)
        ->and(OAuth::revoke($tokens->accessToken, 'access_token')->status)->toBe(200)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401);
});

it('refuses a revoked refresh token and the access token issued with it', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    expect(OAuth::revoke($tokens->refreshToken, 'refresh_token')->status)->toBe(200)
        ->and(OAuth::refresh($tokens->refreshToken)->status)->toBe(400)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401);
});

it('keeps a token that another client asks to revoke', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);

    $response = OAuth::revoke($tokens->accessToken, 'access_token', Fixtures::get()->preregisteredClient()->id);

    expect($response->status)->toBe(200)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

it('answers 200 to the revocation of an unknown token', function (): void {
    expect(OAuth::revoke('not-a-token', 'access_token')->status)->toBe(200);
});

it('links the refresh tokens from before the upgrade to authorizations and treats their replay safely', function (): void {
    $client = Fixtures::get()->preregisteredClient();
    $replaced = OAuth::issue('reader', OAuth::READ, $client);
    $active = TokenSet::from(OAuth::refresh($replaced->refreshToken, ['client_id' => $client->id])->json());
    $otherAccount = OAuth::issue('owner', OAuth::READ, $client);

    // The tables as an earlier version of the module left them.
    Script::run('legacy-refresh-schema.php', [Fixtures::get()->instancePath()]);
    $install = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    expect($install)->toContain('created table full_mcp_authorizations')
        ->toContain('created column full_mcp_refresh_tokens.authorization_id')
        ->toContain('linked')
        ->and(Database::dump('full_mcp_refresh_tokens'))->not->toContain('"authorization_id":null');

    // An active refresh token from before the upgrade keeps working.
    $otherAccount = expectUsableAuthorization($otherAccount, $client);

    $replay = OAuth::refresh($replaced->refreshToken, ['client_id' => $client->id]);

    expect($replay->status)->toBe(400)
        ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant');
    expectRevokedAuthorization($active, $client);
    expectUsableAuthorization($otherAccount, $client);

    $again = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    expect($again)->not->toContain('created');
    expect($again)->not->toContain('linked');
});
