<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\AuthorizationLock;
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
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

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

/**
 * The authorization of the refresh token, read from the tables.
 */
function httpAuthorizationOf(TokenSet $tokens): string
{
    $rows = Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken)]);
    $id = $rows[0]['authorization_id'] ?? null;

    if (!is_string($id)) {
        throw new RuntimeException('The refresh token has no authorization.');
    }

    return $id;
}

/**
 * The stored rows of the authorization and of its tokens, as one string.
 */
function httpAuthorizationState(string $authorizationId): string
{
    $refreshTokens = Database::rows('full_mcp_refresh_tokens', ['authorization_id' => $authorizationId]);
    $accessTokens = array_map(
        static fn (array $row): array => Database::rows('full_mcp_access_tokens', ['fingerprint' => is_string($row['access_token_fingerprint']) ? $row['access_token_fingerprint'] : '']),
        $refreshTokens,
    );

    return (string) json_encode([Database::rows('full_mcp_authorizations', ['id' => $authorizationId]), $refreshTokens, $accessTokens]);
}

/**
 * The stored state of a revoked authorization: the authorization, the given
 * tokens of the authorization, and all its refresh tokens with their access
 * tokens are revoked. This check only reads the tables. It sends no request
 * to the token endpoint, so it cannot revoke what it checks.
 */
function expectRevokedAuthorizationRows(string $authorizationId, TokenSet ...$tokenSets): void
{
    expect(Database::rows('full_mcp_authorizations', ['id' => $authorizationId, 'revoked' => 1]))->toHaveCount(1)
        ->and(Database::rows('full_mcp_refresh_tokens', ['authorization_id' => $authorizationId, 'revoked' => 0]))->toBe([]);

    foreach ($tokenSets as $tokens) {
        expect(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken), 'authorization_id' => $authorizationId, 'revoked' => 1]))->toHaveCount(1)
            ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $tokens->accessToken), 'revoked' => 1]))->toHaveCount(1);
    }

    foreach (Database::rows('full_mcp_refresh_tokens', ['authorization_id' => $authorizationId]) as $row) {
        $fingerprint = is_string($row['access_token_fingerprint']) ? $row['access_token_fingerprint'] : '';

        expect(Database::rows('full_mcp_access_tokens', ['fingerprint' => $fingerprint, 'revoked' => 0]))->toBe([]);
    }
}

/**
 * The stored state of a valid authorization and of its current tokens. This
 * check only reads the tables.
 */
function expectActiveAuthorizationRows(string $authorizationId, TokenSet $tokens): void
{
    expect(Database::rows('full_mcp_authorizations', ['id' => $authorizationId, 'revoked' => 0]))->toHaveCount(1)
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken), 'authorization_id' => $authorizationId, 'revoked' => 0]))->toHaveCount(1)
        ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $tokens->accessToken), 'revoked' => 0]))->toHaveCount(1);
}

/**
 * The stored state of tokens from an earlier version after the install
 * step: the refresh token has no authorization, and it is revoked with its
 * access token. This check only reads the tables.
 */
function expectInvalidatedEarlierTokens(TokenSet $tokens): void
{
    $rows = Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken), 'revoked' => 1]);

    expect($rows)->toHaveCount(1)
        ->and(array_key_exists('authorization_id', $rows[0] ?? []) && $rows[0]['authorization_id'] === null)->toBeTrue()
        ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $tokens->accessToken), 'revoked' => 1]))->toHaveCount(1);
}

/**
 * The authorization of each refresh token, read from the tables: null when
 * it has none.
 *
 * @param list<TokenSet> $tokenSets
 *
 * @return list<mixed>
 */
function httpAuthorizationsOf(array $tokenSets): array
{
    return array_map(static function (TokenSet $tokens): mixed {
        $rows = Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken)]);

        return $rows === [] ? 'no row' : $rows[0]['authorization_id'];
    }, $tokenSets);
}

/**
 * Rotates the refresh token once and returns the new tokens.
 */
function httpRotate(TokenSet $tokens, ?Client $client = null): TokenSet
{
    return TokenSet::from(OAuth::refresh($tokens->refreshToken, $client === null ? [] : ['client_id' => $client->id])->json());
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
    $authorization = httpAuthorizationOf($tokens);
    $otherAuthorization = OAuth::issue('writer', OAuth::WRITE);
    $responses = OAuth::race(OAuth::refreshFields($tokens->refreshToken), 6);
    $winners = array_values(array_filter($responses, static fn (HttpResponse $response): bool => $response->status === 200));
    $rotated = TokenSet::from($winners[0]->json());

    // The requests after the first one present a replaced refresh token.
    // The stored state is read before any other request to the token endpoint.
    expect(httpStatuses($responses))->toBe([200, 400, 400, 400, 400, 400])
        ->and($rotated->scope)->toBe(OAuth::WRITE);
    expectRevokedAuthorizationRows($authorization, $tokens, $rotated);
    expectActiveAuthorizationRows(httpAuthorizationOf($otherAuthorization), $otherAuthorization);
    expectRevokedAuthorization($rotated);
    expectUsableAuthorization($otherAuthorization);
});

it('leaves the authorization revoked in both orders when a replay and the rotation of the active refresh token run at the same time', function (): void {
    $other = OAuth::issue('writer', OAuth::READ);
    $otherAuthorization = httpAuthorizationOf($other);
    $orders = [];

    for ($round = 0; $round < 6; ++$round) {
        $orders[] = expectRefreshRace($other, $otherAuthorization, $round);
    }

    expect(array_values(array_unique($orders)))->toHaveCount(2);
    expectUsableAuthorization($other);
});

it('sees a refresh token left usable in a revoked authorization, and changes no stored row', function (): void {
    $replaced = OAuth::issue('writer', OAuth::READ);
    $active = httpRotate($replaced);
    $successor = httpRotate($active);
    $authorization = httpAuthorizationOf($successor);

    expect(OAuth::refresh($replaced->refreshToken)->status)->toBe(400);
    expectRevokedAuthorizationRows($authorization, $active, $successor);

    // An incorrect final state: the successor of a rotation stays usable.
    httpGrantState('unrevoke', 'refresh', $successor->refreshToken);
    httpGrantState('unrevoke', 'access', $successor->accessToken);
    $state = httpAuthorizationState($authorization);

    $check = static function () use ($authorization, $active, $successor): void {
        expectRevokedAuthorizationRows($authorization, $active, $successor);
    };

    // The failed expectation of the check, not another error.
    expect($check)->toThrow(Exception::class, 'Failed asserting that two arrays are identical.')
        ->and(httpAuthorizationState($authorization))->toBe($state);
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

it('refuses a refresh token whose authorization row is gone, and keeps the token row', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);
    httpGrantState('drop-authorization', $tokens->refreshToken);

    $refused = OAuth::refresh($tokens->refreshToken);

    expect($refused->status)->toBe(400)
        ->and(Json::get($refused->json(), 'error'))->toBe('invalid_grant')
        ->and(Json::get($refused->json(), 'hint'))->toBe('The refresh token has no authorization.')
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken), 'revoked' => 0]))->toHaveCount(1);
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

it('keeps the tokens of a client when another client whose client_id differs only by case presents or revokes them', function (): void {
    $native = Fixtures::get()->preregisteredClient();
    $variant = Fixtures::get()->webClient();
    $tokens = OAuth::issue('reader', OAuth::READ, $native);

    $refresh = OAuth::refresh($tokens->refreshToken, ['client_id' => $variant->id]);
    $revocations = [
        OAuth::revoke($tokens->accessToken, 'access_token', $variant->id),
        OAuth::revoke($tokens->refreshToken, 'refresh_token', $variant->id),
    ];

    expect(strtolower($variant->id))->toBe($native->id)
        ->and($variant->id)->not->toBe($native->id)
        ->and($refresh->status)->toBe(400)
        ->and(Json::get($refresh->json(), 'error'))->toBe('invalid_grant')
        ->and(httpStatuses($revocations))->toBe([200, 200]);
    expectActiveAuthorizationRows(httpAuthorizationOf($tokens), $tokens);
    expectUsableAuthorization($tokens, $native);
});

it('invalidates once the refresh tokens without an authorization, without grouping them, and keeps the identified authorizations', function (): void {
    $native = Fixtures::get()->preregisteredClient();
    $variant = Fixtures::get()->webClient();
    $identified = OAuth::issue('writer', OAuth::READ);
    $firstReplaced = OAuth::issue('reader', OAuth::READ, $native);
    $firstActive = httpRotate($firstReplaced, $native);
    $second = OAuth::issue('reader', OAuth::READ, $native);
    $variantTokens = OAuth::issue('reader', OAuth::READ, $variant);
    $earlier = [$firstReplaced, $firstActive, $second, $variantTokens];

    $authorizations = expectRefreshUpgradePreservesAuthorization($earlier, $identified);

    expectEarlierRefreshRefusals($earlier, $native, $variant, $authorizations);

    $identified = expectUsableAuthorization($identified);

    expectRefreshReinstallPreservesConsents($native, $firstReplaced, $identified);
});

// The setup creates the module tables before the mutation hooks install a
// mutant. This check drops them all, so the install step of this run creates
// them again. It comes before the check of the earlier schema, which adds a
// column to a table that the first install created.
it('creates again each missing module table with the definition of the first install, also when the update path made the tables', function (): void {
    Script::run('legacy-refresh-schema.php', [Fixtures::get()->instancePath()]);
    Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    $tables = Database::moduleTables();
    $definitions = array_map(Database::definition(...), $tables);

    Database::dropModuleTables();
    $install = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    expect(Database::moduleTables())->toBe($tables)
        ->and(array_map(Database::definition(...), $tables))->toBe($definitions)
        ->and($install)->not->toContain('created column');

    foreach ($tables as $table) {
        expect($install)->toContain('created table ' . $table);
    }

    expectUsableAuthorization(OAuth::issue('reader', OAuth::READ));
});

// This check changes the schema, so it comes last: after it, every refresh
// token from before it is revoked.
it('invalidates once the refresh tokens of the earlier schema and creates no authorization for them', function (): void {
    $native = Fixtures::get()->preregisteredClient();
    $variant = Fixtures::get()->webClient();
    $replaced = OAuth::issue('reader', OAuth::READ, $native);
    $active = httpRotate($replaced, $native);
    $otherConsent = OAuth::issue('reader', OAuth::READ, $native);
    $variantTokens = OAuth::issue('reader', OAuth::READ, $variant);
    $otherAccount = OAuth::issue('owner', OAuth::READ, $native);
    $earlier = [$replaced, $active, $otherConsent, $variantTokens, $otherAccount];

    expectLegacyRefreshSchemaUpgrade($earlier);

    $replay = OAuth::refresh($replaced->refreshToken, ['client_id' => $native->id]);
    $refresh = OAuth::refresh($active->refreshToken, ['client_id' => $native->id]);

    expect($replay->status)->toBe(400)
        ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant')
        ->and($refresh->status)->toBe(400)
        ->and(Mcp::initialize($active->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and(Database::rows('full_mcp_authorizations'))->toBe([]);

    expectNewConsentAfterRefreshMigration($native, $replaced);
});

/** @return array{HttpResponse, HttpResponse} */
function raceRefreshRequests(TokenSet $active, TokenSet $replaced, string $authorization, bool $rotationFirst): array
{
    $request = static fn (string $token): array => ['POST', OAuth::endpoint('token_endpoint'), ['Accept' => 'application/json'], OAuth::refreshFields($token)];
    $requests = [$request($active->refreshToken), $request($replaced->refreshToken)];

    // Both requests wait for the lock of the authorization, so the module
    // handles them at the same time. They start in the order of the round.
    Database::lock('full_mcp_authorizations', ['id' => $authorization]);

    try {
        $responses = Http::parallel($rotationFirst ? $requests : array_reverse($requests), 0.5, Database::unlock(...));
    } finally {
        Database::unlock();
    }

    [$rotation, $replay] = $rotationFirst ? $responses : array_reverse($responses);

    return [$rotation, $replay];
}

function expectRefreshRace(TokenSet $other, string $otherAuthorization, int $round): string
{
    // Each round sends 6 OAuth requests. The module accepts 30 per minute from
    // one address, so each round comes from its own address.
    Http::useNewSourceAddress();
    $replaced = OAuth::issue('writer', OAuth::READ);
    $active = httpRotate($replaced);
    $authorization = httpAuthorizationOf($active);
    $rotationFirst = $round % 2 === 0;

    [$rotation, $replay] = raceRefreshRequests($active, $replaced, $authorization, $rotationFirst);
    $successor = $rotation->status === 200 ? [TokenSet::from($rotation->json())] : [];

    // The stored state, right after the race and before any other request
    // to the token endpoint. When the rotation succeeded, the replay that
    // came after it revoked its successor too.
    expectRevokedAuthorizationRows($authorization, $active, ...$successor);
    expectActiveAuthorizationRows($otherAuthorization, $other);

    expect($replay->status)->toBe(400)
        ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant')
        ->and($rotation->status)->toBeIn([200, 400]);

    foreach ([$active, ...$successor] as $tokens) {
        expect(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401);
    }

    return $successor === [] ? 'replay, then rotation' : 'rotation, then replay';
}

/**
 * @param list<TokenSet> $earlier
 */
function expectRefreshUpgradePreservesAuthorization(array $earlier, TokenSet $identified): string
{
    // The rows as an earlier version wrote them, without an authorization: two
    // consents of the same account and client, and a client whose client_id
    // the MySQL collation compares as equal to the first one. The install
    // step also revokes the active tokens without an authorization that an
    // earlier run on the same instance left.
    $left = count(array_filter(
        Database::rows('full_mcp_refresh_tokens', ['revoked' => 0]),
        static fn (array $row): bool => $row['authorization_id'] === null,
    ));
    Script::run('legacy-refresh-tokens.php', [Fixtures::get()->instancePath(), ...array_map(static fn (TokenSet $tokens): string => $tokens->refreshToken, $earlier)]);
    $authorizations = Database::dump('full_mcp_authorizations');

    $install = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    // The stored state right after the install step, before any token
    // request. No earlier token gets an authorization, shared or not.
    expect(httpAuthorizationsOf($earlier))->toBe([null, null, null, null])
        ->and(Database::dump('full_mcp_authorizations'))->toBe($authorizations)
        ->and($install)->toContain(sprintf('revoked %d refresh tokens of an earlier version', 3 + $left));

    foreach ($earlier as $tokens) {
        expectInvalidatedEarlierTokens($tokens);
    }

    expectActiveAuthorizationRows(httpAuthorizationOf($identified), $identified);

    return $authorizations;
}

/**
 * @param array{TokenSet, TokenSet, TokenSet, TokenSet} $earlier
 */
function expectEarlierRefreshRefusals(array $earlier, Client $native, Client $variant, string $authorizations): void
{
    [$firstReplaced, $firstActive, $second, $variantTokens] = $earlier;
    // The earlier tokens are refused after the upgrade and change no authorization.
    $refused = [
        OAuth::refresh($firstReplaced->refreshToken, ['client_id' => $native->id]),
        OAuth::refresh($firstActive->refreshToken, ['client_id' => $native->id]),
        OAuth::refresh($second->refreshToken, ['client_id' => $native->id]),
        OAuth::refresh($variantTokens->refreshToken, ['client_id' => $variant->id]),
    ];

    expect(httpStatuses($refused))->toBe([400, 400, 400, 400])
        ->and(Database::dump('full_mcp_authorizations'))->toBe($authorizations);

    foreach ($earlier as $tokens) {
        expect(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401);
    }
}

function expectRefreshReinstallPreservesConsents(Client $native, TokenSet $firstReplaced, TokenSet $identified): void
{
    // The client asks for consent once. The new authorization stays apart
    // from the earlier tokens.
    $after = OAuth::issue('reader', OAuth::READ, $native);

    expect(OAuth::refresh($firstReplaced->refreshToken, ['client_id' => $native->id])->status)->toBe(400);
    $after = expectUsableAuthorization($after, $native);

    $again = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    expect($again)->not->toContain('created');
    expect($again)->not->toContain('revoked');
    expectActiveAuthorizationRows(httpAuthorizationOf($after), $after);
    expectActiveAuthorizationRows(httpAuthorizationOf($identified), $identified);
    expectUsableAuthorization($after, $native);
    expectUsableAuthorization($identified);
}

/** @param list<TokenSet> $earlier */
function expectLegacyRefreshSchemaUpgrade(array $earlier): void
{
    // The tables as an earlier version of the module left them.
    Script::run('legacy-refresh-schema.php', [Fixtures::get()->instancePath()]);
    $install = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    // The stored state right after the install step, before any token
    // request. No earlier token gets an authorization, shared or not.
    expect(httpAuthorizationsOf($earlier))->toBe([null, null, null, null, null])
        ->and(Database::rows('full_mcp_authorizations'))->toBe([])
        ->and(Database::rows('full_mcp_refresh_tokens', ['revoked' => 0]))->toBe([])
        ->and($install)->toContain('created table full_mcp_authorizations')
        ->toContain('created column full_mcp_refresh_tokens.authorization_id')
        ->toContain('refresh tokens of an earlier version');

    foreach ($earlier as $tokens) {
        expectInvalidatedEarlierTokens($tokens);
    }
}

function expectNewConsentAfterRefreshMigration(Client $native, TokenSet $replaced): void
{
    // The client asks for consent once. The new authorization stays apart
    // from the earlier tokens.
    $after = OAuth::issue('reader', OAuth::READ, $native);

    expect(OAuth::refresh($replaced->refreshToken, ['client_id' => $native->id])->status)->toBe(400);

    $again = Script::run('install-step.sh', [Fixtures::get()->instancePath()]);

    expect($again)->not->toContain('created');
    expect($again)->not->toContain('revoked');
    expectActiveAuthorizationRows(httpAuthorizationOf($after), $after);
    expectUsableAuthorization($after, $native);
}

it('suspends refresh until the API permission returns', function (): void {
    expect(httpRefreshApiPermission(true)->status)->toBe(200);
    $tokens = OAuth::issue('revocable', OAuth::READ);
    $authorization = httpAuthorizationOf($tokens);
    $before = httpAuthorizationState($authorization);

    expect(httpRefreshApiPermission(false)->status)->toBe(200);
    try {
        $response = OAuth::refresh($tokens->refreshToken);
        $call = Mcp::initialize($tokens->accessToken, Mcp::CURRENT);

        expect($response->status)->toBe(400)
            ->and(Json::get($response->json(), 'error'))->toBe('invalid_grant')
            ->and(httpAuthorizationState($authorization))->toBe($before)
            ->and($call->status)->toBe(403)
            ->and(Json::get($call->json(), 'error'))->toBe('forbidden')
            ->and(Json::get($call->json(), 'error_description'))->toBe('The BookStack account has no API access.');
    } finally {
        expect(httpRefreshApiPermission(true)->status)->toBe(200);
    }

    expectUsableAuthorization($tokens);
});

function httpRefreshApiPermission(bool $allowed): HttpResponse
{
    $fixtures = Fixtures::get();

    return $fixtures->nativeApi('PUT', 'roles/' . $fixtures->roleId('revocable'), [
        'permissions' => array_values(array_diff($fixtures->contentPermissions(), $allowed ? [] : ['access-api'])),
    ]);
}

it('refuses MCP and refresh tokens when their account is missing', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);
    httpGrantState('missing-account', $tokens->accessToken, $tokens->refreshToken);
    $authorization = httpAuthorizationOf($tokens);
    $before = httpAuthorizationState($authorization);
    $call = Mcp::initialize($tokens->accessToken, Mcp::CURRENT);
    $refresh = OAuth::refresh($tokens->refreshToken);

    expect($call->status)->toBe(401)
        ->and(Json::get($call->json(), 'error'))->toBe('invalid_token')
        ->and($refresh->status)->toBe(400)
        ->and(Json::get($refresh->json(), 'error'))->toBe('invalid_grant')
        ->and(httpAuthorizationState($authorization))->toBe($before);
});

it('revokes the entire authorization of a supplied token', function (string $hint): void {
    $old = OAuth::issue('writer', OAuth::READ);
    $active = httpRotate($old);
    $other = OAuth::issue('writer', OAuth::READ);
    $token = $hint === 'access_token' ? $old->accessToken : $old->refreshToken;

    expect(OAuth::revoke($token, $hint)->status)->toBe(200);
    expectRevokedAuthorizationRows(httpAuthorizationOf($old), $old, $active);
    expectRevokedAuthorization($active);
    expectUsableAuthorization($other);
})->with(['access_token', 'refresh_token']);

it('revokes the authorization when revocation and rotation run concurrently', function (bool $rotationFirst): void {
    $tokens = OAuth::issue('writer', OAuth::READ);
    $authorization = httpAuthorizationOf($tokens);
    $headers = ['Accept' => 'application/json'];
    $requests = [
        ['POST', OAuth::endpoint('token_endpoint'), $headers, OAuth::refreshFields($tokens->refreshToken)],
        ['POST', OAuth::endpoint('revocation_endpoint'), $headers, [
            'token' => $tokens->accessToken,
            'client_id' => Fixtures::get()->cimdClient()->id,
        ]],
    ];

    Database::lock('full_mcp_authorizations', ['id' => $authorization]);
    try {
        $responses = Http::parallel($rotationFirst ? $requests : array_reverse($requests), 0.5, Database::unlock(...));
    } finally {
        Database::unlock();
    }

    [$rotation, $revocation] = $rotationFirst ? $responses : array_reverse($responses);
    expect($revocation->status)->toBe(200)
        ->and($rotation->status)->toBe($rotationFirst ? 200 : 400);

    $issued = $rotation->status === 200 ? TokenSet::from($rotation->json()) : $tokens;
    expectRevokedAuthorizationRows($authorization, $tokens, $issued);
    expectRevokedAuthorization($issued);
})->with(['rotation first' => true, 'revocation first' => false]);

it('can revoke tokens left without an authorization by an earlier version', function (bool $refresh): void {
    $tokens = OAuth::issue('writer', OAuth::READ);
    if ($refresh) {
        Script::run('legacy-refresh-tokens.php', [Fixtures::get()->instancePath(), $tokens->refreshToken]);
    } else {
        httpGrantState('drop-authorization', $tokens->refreshToken);
    }

    $response = $refresh
        ? OAuth::revoke($tokens->refreshToken, 'access_token')
        : OAuth::revoke($tokens->accessToken, 'refresh_token');

    expect($response->status)->toBe(200)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and(Database::rows('full_mcp_refresh_tokens', [
            'fingerprint' => hash('sha256', $tokens->refreshToken),
            'revoked' => (int) $refresh,
        ]))->toHaveCount(1);
})->with(['access token' => false, 'refresh token' => true]);

it('rolls back the authorization and tokens when an access token update fails', function (): void {
    $tokens = OAuth::issue('writer', OAuth::READ);
    $authorization = httpAuthorizationOf($tokens);
    $before = httpAuthorizationState($authorization);

    $response = Database::withBlockedAccessTokenRevocation(
        $tokens->accessToken,
        static fn (): HttpResponse => OAuth::revoke($tokens->refreshToken, 'refresh_token'),
    );

    expect($response->status)->toBe(500)
        ->and(httpAuthorizationState($authorization))->toBe($before);
    expectUsableAuthorization($tokens);
});

it('refuses unexchanged codes for all clients of a revoked account', function (): void {
    $fixtures = Fixtures::get();
    $account = $fixtures->userId('revocation');
    $native = $fixtures->preregisteredClient();
    $web = $fixtures->webClient();
    $expired = OAuth::code('revocation', OAuth::READ, $native);
    httpGrantState('expire-codes', (string) $account);
    $expiredRows = Database::rows('full_mcp_auth_codes', ['user_id' => $account, 'revoked' => 0]);
    $first = OAuth::code('revocation', OAuth::READ, $native);
    $second = OAuth::code('revocation', OAuth::READ, $web);

    expect(httpAdminRevoke((string) $account)[0])->toBe(0);
    $before = httpIssuedGrants($account);
    expectCodeRefused(OAuth::exchange($first['code'], $first['verifier'], [], $native));
    expectCodeRefused(OAuth::exchange($second['code'], $second['verifier'], [], $web));
    expectCodeRefused(OAuth::exchange($expired['code'], $expired['verifier'], [], $native));

    expect(httpIssuedGrants($account))->toBe($before)
        ->and(Database::rows('full_mcp_auth_codes', ['user_id' => $account, 'revoked' => 0]))->toBe($expiredRows);
});

it('refuses only the unexchanged code for the exact client and account selected', function (): void {
    $fixtures = Fixtures::get();
    $native = $fixtures->preregisteredClient();
    $web = $fixtures->webClient();
    $target = OAuth::code('owner', OAuth::READ, $native);
    $otherClient = OAuth::code('owner', OAuth::READ, $web);
    $otherAccount = OAuth::code('second', OAuth::READ, $native);

    expect(httpAdminRevoke((string) $fixtures->userId('owner'), '--client=' . $native->id)[0])->toBe(0);
    expectCodeRefused(OAuth::exchange($target['code'], $target['verifier'], [], $native));
    expect(OAuth::exchange($otherClient['code'], $otherClient['verifier'], [], $web)->status)->toBe(200)
        ->and(OAuth::exchange($otherAccount['code'], $otherAccount['verifier'], [], $native)->status)->toBe(200);
});

it('reports the authorization and unused code counts in the command and its warning', function (): void {
    $account = (string) Fixtures::get()->userId('owner');
    $client = Fixtures::get()->preregisteredClient();
    expect(httpAdminRevoke($account, '--client=' . $client->id)[0])->toBe(0);
    $tokens = OAuth::issue('owner', OAuth::READ, $client);
    OAuth::code('owner', OAuth::READ, $client);
    OAuth::code('owner', OAuth::READ, $client);

    $logStart = strlen(httpOAuthLog());
    [$status, $output] = httpAdminRevoke($account, '--client=' . $client->id);

    expect($status)->toBe(0)->and($output)->toBe('Revoked 1 authorization(s) and 2 unused authorization code(s).');
    expectOAuthRevocationWarning($logStart, 'OAuth authorizations revoked by administrator.', (int) $account, $client->id, 1, 2, $tokens);
    expect(httpAdminRevoke($account, '--client=' . $client->id)[1])->toBe('Revoked 0 authorization(s) and 0 unused authorization code(s).');
});

it('leaves no usable grant when code exchange races account revocation', function (bool $exchangeFirst): void {
    $fixtures = Fixtures::get();
    $account = $fixtures->userId('owner');
    $client = $fixtures->preregisteredClient();
    $codeIds = static fn (): array => array_map(
        static fn (array $row): string => Json::string($row, 'id'),
        Database::rows('full_mcp_auth_codes', ['user_id' => $account]),
    );
    $before = $codeIds();
    $code = OAuth::code('owner', OAuth::READ, $client);
    $new = array_values(array_diff($codeIds(), $before));
    $id = $new[0];

    [$exchange, $revocation] = raceCodeExchangeAndAccountRevocation($account, $id, $client, $code, $exchangeFirst);
    expect($revocation->exitCode())->toBe(0);
    if ($exchangeFirst) {
        expect($exchange->status)->toBe(200);
        $tokens = TokenSet::from($exchange->json());
        expectRevokedAuthorizationRows(httpAuthorizationOf($tokens), $tokens);
        expectRevokedAuthorization($tokens, $client);
    } else {
        expectCodeRefused($exchange);
    }
})->with(['exchange first' => true, 'revocation first' => false]);

/**
 * @param array{code: string, verifier: string, consent: ?string} $code
 *
 * @return array{HttpResponse, ProcessResult}
 */
function raceCodeExchangeAndAccountRevocation(int $account, string $id, Client $client, array $code, bool $exchangeFirst): array
{
    $command = (new PendingProcess(new Factory()))->path(Fixtures::get()->instancePath())->timeout(20);
    $start = static fn (): InvokedProcess => $command->start(['php', 'artisan', 'bookstack-full-mcp:revoke', (string) $account, '--client=' . $client->id]);
    $request = ['POST', OAuth::endpoint('token_endpoint'), ['Accept' => 'application/json'], OAuth::exchangeFields($code['code'], $code['verifier'], [], $client)];

    Database::lock('full_mcp_auth_codes', ['id' => $id]);
    try {
        if (!$exchangeFirst) {
            $revocation = $start();
            AuthorizationLock::waitForCodes(1, $revocation);
        }

        [$exchange] = Http::parallel([$request], 0, static function () use ($exchangeFirst, $start, &$revocation): void {
            if ($exchangeFirst) {
                AuthorizationLock::waitForCodes(1);
                $revocation = $start();
            }

            AuthorizationLock::waitForCodes(2, $revocation);
            Database::unlock();
        });
    } finally {
        Database::unlock();
        $result = isset($revocation) ? $revocation->wait() : null;
    }

    return [$exchange, $result ?? throw new LogicException('The revocation command did not start.')];
}

/** @return array<string, list<array<string, mixed>>> */
function httpIssuedGrants(int $account): array
{
    $rows = [];
    foreach (['authorizations', 'access_tokens', 'refresh_tokens'] as $table) {
        $rows[$table] = Database::rows('full_mcp_' . $table, ['user_id' => $account]);
    }

    return $rows;
}

function expectCodeRefused(HttpResponse $response): void
{
    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBe('invalid_grant');
}

function expectOtherClientState(TokenSet $tokens, Client $client, bool $filtered): void
{
    if ($filtered) {
        expectUsableAuthorization($tokens, $client);

        return;
    }

    expectRevokedAuthorizationRows(httpAuthorizationOf($tokens), $tokens);
    expectRevokedAuthorization($tokens, $client);
}

it('stops only the selected account authorizations from the admin command', function (bool $filter): void {
    $owner = OAuth::issue('owner', OAuth::READ);
    $fixtures = Fixtures::get();
    $native = $fixtures->preregisteredClient();
    $variant = $fixtures->webClient();
    $userId = $fixtures->userId('revocation');
    OAuth::code('revocation', OAuth::READ, $native);
    httpGrantState('expire-codes', (string) $userId);
    $target = OAuth::issue('revocation', OAuth::READ, $native);
    $otherClient = OAuth::issue('revocation', OAuth::READ, $variant);
    $otherUser = OAuth::issue('second', OAuth::READ, $native);
    $rows = Database::rows('full_mcp_authorizations', ['user_id' => $userId, 'revoked' => 0]);
    $selected = $filter ? array_filter($rows, static fn (array $row): bool => $row['client_id'] === $native->id) : $rows;
    $args = $filter ? [$fixtures->email('revocation'), '--client=' . $native->id] : [(string) $userId];
    $logStart = strlen(httpOAuthLog());
    [$status, $output] = httpAdminRevoke(...$args);

    expect($status)->toBe(0)->and($output)->toContain('Revoked ' . count($selected) . ' authorization(s) and 0 unused authorization code(s).');
    expectRevokedAuthorizationRows(httpAuthorizationOf($target), $target);
    expectRevokedAuthorization($target, $native);
    expectUsableAuthorization($otherUser, $native);
    expect(Mcp::initialize($owner->accessToken, Mcp::CURRENT)->status)->toBe(200);

    expectOtherClientState($otherClient, $variant, $filter);
    expectOAuthRevocationWarning($logStart, 'OAuth authorizations revoked by administrator.', $userId, $filter ? $native->id : null, count($selected), 0, $target);
})->with(['selected client' => true, 'all clients' => false]);

it('revokes both account authorizations after a concurrent rotation inserts tokens', function (): void {
    $fixtures = Fixtures::get();
    $account = $fixtures->userId('revocation');
    expect(httpAdminRevoke((string) $account)[0])->toBe(0);

    // Put these two IDs next to each other, after the generated hexadecimal IDs.
    $suffix = bin2hex(random_bytes(15));
    $first = 'g' . $suffix . '0';
    $second = 'g' . $suffix . '1';
    $grant = ['user_id' => $account, 'client_id' => $fixtures->preregisteredClient()->id];
    foreach ([$first, $second] as $id) {
        Database::insert('full_mcp_authorizations', ['id' => $id] + $grant);
        insertAccountRevocationPair($id, '1' . substr(hash('sha256', $id), 1), $grant);
    }

    $rotationRefresh = str_repeat('0', 34) . $suffix;
    $result = rotateDuringAccountRevocation($second, $rotationRefresh, $grant);

    expect($result->exitCode())->toBe(0)
        ->and($result->output())->toContain('Revoked 2 authorization(s) and 0 unused authorization code(s).');
    expectRevokedAuthorizationRows($first);
    expectRevokedAuthorizationRows($second);
    expect(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => $rotationRefresh, 'revoked' => 1]))->toHaveCount(1)
        ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $rotationRefresh), 'revoked' => 1]))->toHaveCount(1);
});

/** @param array{user_id: int, client_id: string} $grant */
function rotateDuringAccountRevocation(string $id, string $refreshFingerprint, array $grant): ProcessResult
{
    $command = (new PendingProcess(new Factory()))->path(Fixtures::get()->instancePath())->timeout(20);
    Database::lock('full_mcp_authorizations', ['id' => $id]);

    try {
        $revocation = $command->start(['php', 'artisan', 'bookstack-full-mcp:revoke', (string) $grant['user_id']]);
        AuthorizationLock::wait($id);
        // Insert before the second authorization's first refresh entry in the index.
        insertAccountRevocationPair($id, $refreshFingerprint, $grant);
    } finally {
        Database::unlock();
        $result = isset($revocation) ? $revocation->wait() : null;
    }

    return $result;
}

/** @param array{user_id: int, client_id: string} $grant */
function insertAccountRevocationPair(string $id, string $refreshFingerprint, array $grant): void
{
    $grant += ['scopes' => json_encode([OAuth::READ], JSON_THROW_ON_ERROR), 'resource' => Fixtures::get()->resource(), 'expires_at' => '2099-01-01 00:00:00'];
    $accessFingerprint = hash('sha256', $refreshFingerprint);
    Database::insert('full_mcp_access_tokens', ['fingerprint' => $accessFingerprint] + $grant);
    Database::insert('full_mcp_refresh_tokens', [
        'fingerprint' => $refreshFingerprint,
        'access_token_fingerprint' => $accessFingerprint,
        'authorization_id' => $id,
    ] + $grant);
}

it('rejects an unknown account in the admin command', function (): void {
    [$status, $output] = httpAdminRevoke('missing-account@example.test');

    expect($status)->not->toBe(0)->and($output)->toContain('BookStack account not found.');
});

it('requires a value when the admin command receives a client option', function (string $option): void {
    $tokens = OAuth::issue('owner', OAuth::READ);

    [$status, $output] = httpAdminRevoke((string) Fixtures::get()->userId('owner'), $option);

    expect($status)->not->toBe(0)->and($output)->toContain('The --client option requires a client ID.');
    expectUsableAuthorization($tokens);
})->with(['--client', '--client=']);

it('logs only the origin and path of the CIMD client revoked by the administrator', function (): void {
    $fixtures = Fixtures::get();
    $account = $fixtures->userId('second');
    $client = httpQueryClient();
    $tokens = OAuth::issue('second', OAuth::READ, $client);

    $logStart = strlen(httpOAuthLog());
    expect(httpAdminRevoke((string) $account, '--client=' . $client->id)[0])->toBe(0);
    expectOAuthRevocationWarning($logStart, 'OAuth authorizations revoked by administrator.', $account, $fixtures->cimdClientId('with-query.json'), 1, 0, $tokens);
});

it('logs at most 2048 characters of a longer client option, and revokes only the exact client', function (): void {
    $account = Fixtures::get()->userId('second');
    $option = 'https://client.example.test/' . str_repeat('a', 2100);
    $prefix = substr($option, 0, 2048);
    $authorization = bin2hex(random_bytes(16));
    Database::insert('full_mcp_authorizations', ['id' => $authorization, 'user_id' => $account, 'client_id' => $prefix]);

    $logStart = strlen(httpOAuthLog());
    expect(httpAdminRevoke((string) $account, '--client=' . $option)[0])->toBe(0);
    expectOAuthRevocationWarning($logStart, 'OAuth authorizations revoked by administrator.', $account, $prefix, 0, 0);
    expect(Database::rows('full_mcp_authorizations', ['id' => $authorization, 'client_id' => $prefix, 'revoked' => 0]))->toHaveCount(1);
});

it('logs a replay revocation without token data', function (bool $useCimd): void {
    $fixtures = Fixtures::get();
    $client = $useCimd ? httpQueryClient() : $fixtures->preregisteredClient();
    $old = OAuth::issue('second', OAuth::READ, $client);
    $active = httpRotate($old, $client);

    $logStart = strlen(httpOAuthLog());
    expect(OAuth::refresh($old->refreshToken, ['client_id' => $client->id])->status)->toBe(400)
        ->and(OAuth::refresh($old->refreshToken, ['client_id' => $client->id])->status)->toBe(400);
    expectOAuthRevocationWarning(
        $logStart,
        'OAuth authorization revoked after refresh token replay.',
        $fixtures->userId('second'),
        $useCimd ? $fixtures->cimdClientId('with-query.json') : $client->id,
        1,
        null,
        $old,
        $active,
    );
})->with(['CIMD client' => true, 'preregistered client' => false]);

function httpQueryClient(): Client
{
    return new Client(Fixtures::get()->cimdClientId('with-query.json?label=fixture-value'), 'https://client.example.test/callback');
}

/** @return array{int, string} */
function httpAdminRevoke(string ...$arguments): array
{
    $command = array_map(escapeshellarg(...), [
        'php', 'artisan', 'bookstack-full-mcp:revoke', ...$arguments,
    ]);
    exec('cd ' . escapeshellarg(Fixtures::get()->instancePath()) . ' && ' . implode(' ', $command) . ' 2>&1', $lines, $status);

    return [$status, implode("\n", $lines)];
}

function expectOAuthRevocationWarning(int $logStart, string $message, int $userId, ?string $client, int $count, ?int $codeCount, TokenSet ...$pairs): void
{
    $log = substr(httpOAuthLog(), $logStart);
    $context = ['user_id' => $userId, 'client_id' => $client, 'count' => $count];
    if ($codeCount !== null) {
        $context['code_count'] = $codeCount;
    }

    $warning = "production.WARNING: $message ";
    $matching = array_values(array_filter(explode("\n", $log), static fn (string $line): bool => str_contains($line, $warning)));
    expect($matching)->toHaveCount(1);
    $entry = $matching[0];
    $actual = explode($warning, $entry, 2)[1] ?? '';
    $logged = json_decode(trim($actual), true, flags: JSON_THROW_ON_ERROR);
    expect(is_array($logged) ? Json::get($logged, 'client_id') : null)->toBe($client)
        ->and($logged)->toBe($context);

    foreach ($pairs as $tokens) {
        foreach ([$tokens->accessToken, $tokens->refreshToken] as $token) {
            expect(str_contains($entry, $token) || str_contains($entry, hash('sha256', $token)))->toBeFalse();
        }
    }
}

function httpOAuthLog(): string
{
    $path = Fixtures::get()->instancePath() . '/storage/logs/laravel.log';

    return is_file($path) ? (string) file_get_contents($path) : '';
}
