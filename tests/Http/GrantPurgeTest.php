<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;
use BookStackFullMcp\Tests\Http\Support\TokenSet;

/*
 * The purge command deletes the codes and the tokens whose expiry date has
 * passed, then the authorizations that have no refresh token left. The
 * administrator runs it on a schedule.
 */

const PURGE_TABLES = ['full_mcp_auth_codes', 'full_mcp_access_tokens', 'full_mcp_refresh_tokens', 'full_mcp_authorizations'];

const PURGE_PAST = '2000-01-01 00:00:00';

const PURGE_FUTURE = '2099-01-01 00:00:00';

/**
 * Runs an Artisan command of the module in the test instance.
 *
 * @return array{int, string} the exit code and the output
 */
function httpPurgeArtisan(string ...$arguments): array
{
    $command = implode(' ', array_map(escapeshellarg(...), ['php', 'artisan', ...$arguments]));
    exec('cd ' . escapeshellarg(Fixtures::get()->instancePath()) . ' && ' . $command . ' 2>&1', $lines, $status);

    return [$status, implode("\n", $lines)];
}

/**
 * The number of rows of each module table.
 *
 * @return array<string, int>
 */
function httpPurgeRowCounts(): array
{
    $counts = [];
    foreach (PURGE_TABLES as $table) {
        $counts[$table] = count(Database::rows($table));
    }

    return $counts;
}

/**
 * @return array{user_id: int, client_id: string, scopes: string, resource: string, revoked: int, expires_at: string}
 */
function httpPurgeGrant(string $expiresAt, int $revoked): array
{
    return [
        'user_id' => Fixtures::get()->userId('source'),
        'client_id' => Fixtures::get()->preregisteredClient()->id,
        'scopes' => json_encode([OAuth::READ], JSON_THROW_ON_ERROR),
        'resource' => Fixtures::get()->resource(),
        'revoked' => $revoked,
        'expires_at' => $expiresAt,
    ];
}

/**
 * Inserts an unused and a used code, and a refresh token of the
 * authorization with its access token, for each revoked state.
 *
 * @return array{codes: list<string>, tokens: list<string>}
 */
function httpPurgeInsertGrants(string $authorization, string $expiresAt): array
{
    $codes = [];
    $tokens = [];
    foreach ([0, 1] as $revoked) {
        $code = 'purge-' . bin2hex(random_bytes(12));
        Database::insert('full_mcp_auth_codes', ['id' => $code] + httpPurgeGrant($expiresAt, $revoked));
        $codes[] = $code;
        $tokens[] = httpPurgeInsertTokens($authorization, httpPurgeGrant($expiresAt, $revoked));
    }

    return ['codes' => $codes, 'tokens' => $tokens];
}

/**
 * Inserts a refresh token of the authorization and its access token.
 *
 * @param array<string, int|string> $grant
 *
 * @return string the fingerprint of the refresh token. The fingerprint of its access token is the SHA-256 hash of this value.
 */
function httpPurgeInsertTokens(string $authorization, array $grant): string
{
    $refresh = hash('sha256', random_bytes(16));
    Database::insert('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $refresh)] + $grant);
    Database::insert('full_mcp_refresh_tokens', [
        'fingerprint' => $refresh,
        'access_token_fingerprint' => hash('sha256', $refresh),
        'authorization_id' => $authorization,
    ] + $grant);

    return $refresh;
}

function httpPurgeInsertAuthorization(): string
{
    $id = bin2hex(random_bytes(16));
    Database::insert('full_mcp_authorizations', [
        'id' => $id,
        'user_id' => Fixtures::get()->userId('source'),
        'client_id' => Fixtures::get()->preregisteredClient()->id,
    ]);

    return $id;
}

/**
 * @param array{codes: list<string>, tokens: list<string>} $grants
 */
function expectPurgedGrants(array $grants, bool $kept): void
{
    $count = $kept ? 1 : 0;
    foreach ($grants['codes'] as $code) {
        expect(Database::rows('full_mcp_auth_codes', ['id' => $code]))->toHaveCount($count);
    }

    foreach ($grants['tokens'] as $refresh) {
        expect(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => $refresh]))->toHaveCount($count)
            ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $refresh)]))->toHaveCount($count);
    }
}

it('deletes the expired codes and tokens, gives the count of each table, and keeps the rows that are not expired, used or revoked included', function (): void {
    $active = httpPurgeInsertAuthorization();
    $expired = httpPurgeInsertAuthorization();
    $kept = httpPurgeInsertGrants($active, PURGE_FUTURE);
    $gone = httpPurgeInsertGrants($active, PURGE_PAST);
    $lastToken = httpPurgeInsertTokens($expired, httpPurgeGrant(PURGE_PAST, 0));
    $start = date('Y-m-d H:i:s');
    $before = httpPurgeRowCounts();

    [$status, $output] = httpPurgeArtisan('bookstack-full-mcp:purge');

    $after = httpPurgeRowCounts();
    expect($status)->toBe(0);
    foreach (PURGE_TABLES as $table) {
        expect($output)->toContain(sprintf('deleted %d row(s) from table %s', $before[$table] - $after[$table], $table));
    }

    expect($before['full_mcp_auth_codes'] - $after['full_mcp_auth_codes'])->toBeGreaterThanOrEqual(2)
        ->and($before['full_mcp_refresh_tokens'] - $after['full_mcp_refresh_tokens'])->toBeGreaterThanOrEqual(3)
        ->and(Database::rows('full_mcp_authorizations', ['id' => $active]))->toHaveCount(1)
        ->and(Database::rows('full_mcp_authorizations', ['id' => $expired]))->toBe([])
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => $lastToken]))->toBe([]);
    expectPurgedGrants($kept, true);
    expectPurgedGrants($gone, false);

    foreach (['full_mcp_auth_codes', 'full_mcp_access_tokens', 'full_mcp_refresh_tokens'] as $table) {
        $expiredRows = array_filter(Database::rows($table), static fn (array $row): bool => Json::string($row, 'expires_at') <= $start);
        expect($expiredRows)->toBe([]);
    }
});

it('deletes more expired rows than one batch of the purge', function (): void {
    $grant = httpPurgeGrant(PURGE_PAST, 0);
    $columns = '`' . implode('`, `', ['id', ...array_keys($grant)]) . '`';
    $row = '(' . implode(', ', array_fill(0, count($grant) + 1, '?')) . ')';
    $values = [];
    foreach (range(1, 1001) as $number) {
        array_push($values, 'purge-batch-' . $number . '-' . bin2hex(random_bytes(6)), ...array_values($grant));
    }

    Database::pdo()->prepare(sprintf(
        'INSERT INTO `%sfull_mcp_auth_codes` (%s) VALUES %s',
        Fixtures::get()->database()['prefix'],
        $columns,
        implode(', ', array_fill(0, 1001, $row)),
    ))->execute($values);

    $before = count(Database::rows('full_mcp_auth_codes'));
    [$status, $output] = httpPurgeArtisan('bookstack-full-mcp:purge');
    $deleted = $before - count(Database::rows('full_mcp_auth_codes'));

    expect($status)->toBe(0)
        ->and($deleted)->toBeGreaterThanOrEqual(1001)
        ->and($output)->toContain(sprintf('deleted %d row(s) from table full_mcp_auth_codes', $deleted))
        ->and(array_filter(Database::rows('full_mcp_auth_codes'), static fn (array $row): bool => str_starts_with(Json::string($row, 'id'), 'purge-batch-')))->toBe([]);
});

it('still detects the replay of a used refresh token after the purge, and revokes its authorization', function (): void {
    $old = OAuth::issue('destination', OAuth::READ);
    $rotation = OAuth::refresh($old->refreshToken);
    expect($rotation->status)->toBe(200);
    $active = TokenSet::from($rotation->json());
    Script::run('grant-state.php', [Fixtures::get()->instancePath(), 'expire', 'access', $old->accessToken]);

    [$status] = httpPurgeArtisan('bookstack-full-mcp:purge');

    expect($status)->toBe(0)
        ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $old->accessToken)]))->toBe([])
        ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $old->refreshToken), 'revoked' => 1]))->toHaveCount(1);

    $replay = OAuth::refresh($old->refreshToken);
    $refresh = OAuth::refresh($active->refreshToken);

    expect($replay->status)->toBe(400)
        ->and(Json::get($replay->json(), 'error'))->toBe('invalid_grant')
        ->and(Mcp::initialize($active->accessToken, Mcp::CURRENT)->status)->toBe(401)
        ->and($refresh->status)->toBe(400)
        ->and(Json::get($refresh->json(), 'error'))->toBe('invalid_grant');
});

it('removes from the counts of the revoke command an authorization whose rows the purge deleted, and keeps the other authorizations of the account', function (): void {
    $account = (string) Fixtures::get()->userId('reader');
    // OAuth::token() never uses this client, so the revocations leave the cached tokens usable.
    $client = Fixtures::get()->preregisteredClient();
    $cached = OAuth::token('reader', OAuth::READ);
    expect(httpPurgeArtisan('bookstack-full-mcp:revoke', $account, '--client=' . $client->id)[0])->toBe(0);
    $tokens = OAuth::issue('reader', OAuth::READ, $client);
    $authorization = Json::string(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => hash('sha256', $tokens->refreshToken)])[0] ?? [], 'authorization_id');
    foreach (['access' => $tokens->accessToken, 'refresh' => $tokens->refreshToken] as $kind => $token) {
        Script::run('grant-state.php', [Fixtures::get()->instancePath(), 'expire', $kind, $token]);
    }

    [$purge] = httpPurgeArtisan('bookstack-full-mcp:purge');
    [$status, $output] = httpPurgeArtisan('bookstack-full-mcp:revoke', $account, '--client=' . $client->id);

    expect($authorization)->not->toBe('')
        ->and($purge)->toBe(0)
        ->and(Database::rows('full_mcp_authorizations', ['id' => $authorization]))->toBe([])
        ->and($status)->toBe(0)
        ->and($output)->toContain('Revoked 0 authorization(s) and 0 unused authorization code(s).')
        ->and(Mcp::initialize($cached->accessToken, Mcp::CURRENT)->status)->toBe(200);
});
