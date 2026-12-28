<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;
use Illuminate\Database\QueryException;

/*
 * When an administrator deletes a BookStack account, BookStack deletes its
 * native API tokens. The module then deletes the codes, the tokens and the
 * authorizations of the account. A failure of this step does not stop the
 * deletion of the account.
 */

const DELETION_TABLES = ['full_mcp_auth_codes', 'full_mcp_access_tokens', 'full_mcp_refresh_tokens', 'full_mcp_authorizations'];

const DELETION_FAILURE = 'OAuth grants of a deleted BookStack account were not deleted.';

/**
 * Creates a BookStack account with API access through the REST API of BookStack.
 */
function httpDeletionNewAccount(): int
{
    $response = Fixtures::get()->nativeApi('POST', 'users', [
        'name' => 'HTTP Deleted ' . bin2hex(random_bytes(4)),
        'email' => 'http-deleted-' . bin2hex(random_bytes(6)) . '@example.test',
        'password' => bin2hex(random_bytes(12)),
        'roles' => [Fixtures::get()->roleId('reader')],
        'send_invite' => false,
    ]);
    expect($response->status)->toBe(200);

    return Json::int($response->json(), 'id');
}

/**
 * Gives the account an unused and a used code, an active pair of tokens and
 * a replaced pair of tokens, in one authorization.
 *
 * @return list<string> the codes and the tokens, which the log must not contain
 */
function httpDeletionGrants(int $userId): array
{
    $grant = [
        'user_id' => $userId,
        'client_id' => Fixtures::get()->preregisteredClient()->id,
        'scopes' => json_encode([OAuth::READ], JSON_THROW_ON_ERROR),
        'resource' => Fixtures::get()->resource(),
        'expires_at' => '2099-01-01 00:00:00',
    ];
    $authorization = bin2hex(random_bytes(16));
    Database::insert('full_mcp_authorizations', ['id' => $authorization, 'user_id' => $userId, 'client_id' => $grant['client_id']]);

    $secrets = [];
    foreach ([0, 1] as $revoked) {
        $code = 'deletion-' . bin2hex(random_bytes(12));
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        Database::insert('full_mcp_auth_codes', ['id' => $code, 'revoked' => $revoked] + $grant);
        Database::insert('full_mcp_access_tokens', ['fingerprint' => hash('sha256', $access), 'revoked' => $revoked] + $grant);
        Database::insert('full_mcp_refresh_tokens', [
            'fingerprint' => hash('sha256', $refresh),
            'access_token_fingerprint' => hash('sha256', $access),
            'authorization_id' => $authorization,
            'revoked' => $revoked,
        ] + $grant);
        array_push($secrets, $code, $access, $refresh);
    }

    return $secrets;
}

/**
 * The rows of the module tables for one account, or for all other accounts.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function httpDeletionRows(int $userId, bool $ofAccount): array
{
    $rows = [];
    foreach (DELETION_TABLES as $table) {
        $rows[$table] = array_values(array_filter(
            Database::rows($table),
            static fn (array $row): bool => (Json::int($row, 'user_id') === $userId) === $ofAccount,
        ));
    }

    return $rows;
}

/**
 * Blocks the deletion of one access token row using only schema privileges:
 * a copy of the row in another table refers to it with a foreign key.
 *
 * @template T
 * @param Closure(): T $action
 * @return T
 */
function httpDeletionWithBlockedAccessToken(string $fingerprint, Closure $action): mixed
{
    $prefix = Fixtures::get()->database()['prefix'];
    $table = $prefix . 'full_mcp_access_tokens';
    $blocker = $prefix . 'refuse_access_token_delete';
    $pdo = Database::pdo();

    $pdo->exec("CREATE TABLE `$blocker` LIKE `$table`");
    try {
        $pdo->prepare("INSERT INTO `$blocker` SELECT * FROM `$table` WHERE fingerprint = ?")->execute([$fingerprint]);
        $pdo->exec("ALTER TABLE `$blocker` ADD CONSTRAINT `{$blocker}_fk` FOREIGN KEY (fingerprint) REFERENCES `$table` (fingerprint)");

        return $action();
    } finally {
        $pdo->exec("DROP TABLE `$blocker`");
    }
}

function httpDeletionLogPath(): string
{
    return Fixtures::get()->instancePath() . '/storage/logs/laravel.log';
}

/**
 * The output of the PHP server of the instance, which also gets the PHP error log.
 */
function httpDeletionServerLogPath(): string
{
    return Fixtures::get()->runPath() . '/bookstack.log';
}

function httpDeletionLogSize(string $path): int
{
    clearstatcache(true, $path);

    return is_file($path) ? (int) filesize($path) : 0;
}

/**
 * The context of each failure entry of a log, after a byte offset.
 *
 * @param non-empty-string $marker
 * @param list<string> $secrets the codes and the tokens, which the log must not contain
 * @return list<mixed>
 */
function httpDeletionFailures(string $path, int $offset, string $marker, array $secrets): array
{
    $log = (string) file_get_contents($path, offset: $offset);
    foreach ($secrets as $secret) {
        expect(str_contains($log, $secret))->toBeFalse()
            ->and(str_contains($log, hash('sha256', $secret)))->toBeFalse();
    }

    $lines = array_filter(explode("\n", $log), static fn (string $line): bool => str_contains($line, $marker));

    return array_values(array_map(
        static fn (string $line): mixed => json_decode(trim(explode($marker, $line, 2)[1]), true),
        $lines,
    ));
}

/**
 * Makes the BookStack log unable to write: a folder takes the place of the
 * log file. Puts the log file back after the action.
 *
 * @template T
 * @param Closure(): T $action
 * @return T
 */
function httpDeletionWithUnwritableLog(Closure $action): mixed
{
    $path = httpDeletionLogPath();
    $saved = $path . '.saved';
    $hadLog = is_file($path);
    if ($hadLog) {
        expect(rename($path, $saved))->toBeTrue();
    }
    expect(mkdir($path))->toBeTrue();

    try {
        return $action();
    } finally {
        rmdir($path);
        if ($hadLog) {
            rename($saved, $path);
        }
    }
}

it('deletes the codes, the tokens and the authorizations of a deleted account, and keeps those of the other accounts', function (): void {
    $userId = httpDeletionNewAccount();
    httpDeletionGrants($userId);
    $other = OAuth::issue('reader', OAuth::READ);
    $others = httpDeletionRows($userId, false);
    foreach (httpDeletionRows($userId, true) as $table => $rows) {
        expect($rows)->not->toBe([], $table);
    }

    $deletion = Fixtures::get()->nativeApi('DELETE', 'users/' . $userId);

    expect($deletion->status)->toBe(204)
        ->and(Fixtures::get()->nativeApi('GET', 'users/' . $userId)->status)->toBe(404)
        ->and(httpDeletionRows($userId, true))->toBe(array_fill_keys(DELETION_TABLES, []))
        ->and(httpDeletionRows($userId, false))->toBe($others)
        ->and(Mcp::initialize($other->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

it('deletes the account when the module cannot delete its grants, and logs the failure without a code, a token or a fingerprint', function (): void {
    $userId = httpDeletionNewAccount();
    $secrets = httpDeletionGrants($userId);
    $before = httpDeletionRows($userId, true);
    $logStart = httpDeletionLogSize(httpDeletionLogPath());
    $serverLogStart = httpDeletionLogSize(httpDeletionServerLogPath());

    $deletion = httpDeletionWithBlockedAccessToken(
        hash('sha256', $secrets[1]),
        static fn () => Fixtures::get()->nativeApi('DELETE', 'users/' . $userId),
    );

    expect($deletion->status)->toBe(204)
        ->and(Fixtures::get()->nativeApi('GET', 'users/' . $userId)->status)->toBe(404)
        ->and(httpDeletionFailures(httpDeletionLogPath(), $logStart, 'production.ERROR: ' . DELETION_FAILURE . ' ', $secrets))
        ->toBe([['user_id' => $userId, 'exception' => QueryException::class]])
        ->and(httpDeletionFailures(httpDeletionServerLogPath(), $serverLogStart, DELETION_FAILURE . ' ', $secrets))->toBe([])
        ->and(httpDeletionRows($userId, true))->toBe($before);
});

it('deletes the account, answers 204 and writes the failure in the PHP error log when the module cannot delete its grants and the BookStack log cannot write', function (): void {
    $userId = httpDeletionNewAccount();
    $secrets = httpDeletionGrants($userId);
    $before = httpDeletionRows($userId, true);
    $serverLogStart = httpDeletionLogSize(httpDeletionServerLogPath());

    $deletion = httpDeletionWithUnwritableLog(static fn () => httpDeletionWithBlockedAccessToken(
        hash('sha256', $secrets[1]),
        static fn () => Fixtures::get()->nativeApi('DELETE', 'users/' . $userId),
    ));

    expect($deletion->status)->toBe(204)
        ->and(Fixtures::get()->nativeApi('GET', 'users/' . $userId)->status)->toBe(404)
        ->and(httpDeletionRows($userId, true))->toBe($before)
        ->and(httpDeletionFailures(httpDeletionServerLogPath(), $serverLogStart, DELETION_FAILURE . ' ', $secrets))
        ->toBe([['user_id' => $userId, 'exception' => QueryException::class]]);
});

it('deletes nothing and logs nothing when the detail of a user_delete activity is not an account', function (): void {
    $userId = httpDeletionNewAccount();
    httpDeletionGrants($userId);
    $before = httpDeletionRows($userId, true);
    $logStart = httpDeletionLogSize(httpDeletionLogPath());

    Script::run('log-activity.php', [Fixtures::get()->instancePath(), (string) $userId]);

    expect(httpDeletionRows($userId, true))->toBe($before)
        ->and(httpDeletionLogSize(httpDeletionLogPath()))->toBe($logStart)
        ->and(Fixtures::get()->nativeApi('GET', 'users/' . $userId)->status)->toBe(200);
});
