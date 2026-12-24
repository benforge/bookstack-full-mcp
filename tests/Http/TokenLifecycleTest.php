<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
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
    $reuse = OAuth::refresh($tokens->refreshToken);
    $rotated = TokenSet::from($first->json());

    expect($first->status)->toBe(200)
        ->and($rotated->scope)->toBe(OAuth::WRITE)
        ->and($rotated->refreshToken)->not->toBe($tokens->refreshToken)
        ->and($rotated->accessToken)->not->toBe($tokens->accessToken)
        ->and($reuse->status)->toBe(400)
        ->and(Json::get($reuse->json(), 'error'))->toBe('invalid_grant')
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and(Mcp::initialize($rotated->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

it('rotates a refresh token once when several requests use it at the same time', function (): void {
    $tokens = OAuth::issue('writer', OAuth::WRITE);
    $responses = OAuth::race(OAuth::refreshFields($tokens->refreshToken), 6);
    $winners = array_values(array_filter($responses, static fn (HttpResponse $response): bool => $response->status === 200));
    $rotated = TokenSet::from($winners[0]->json());

    expect(httpStatuses($responses))->toBe([200, 400, 400, 400, 400, 400])
        ->and($rotated->scope)->toBe(OAuth::WRITE)
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $rotated->refreshToken), 'revoked' => 0]))->toHaveCount(1)
        ->and(OAuth::refresh($rotated->refreshToken)->status)->toBe(200);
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
