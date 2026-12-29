<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ExpiredGrants;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\Schema;
use BookStackFullMcp\OAuth\StoredGrant;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @param Closure(MySqlConnection): void $check
 */
function checkGrantTransaction(Closure $check): void
{
    $connection = new MySqlConnection(Database::pdo(), tablePrefix: Fixtures::get()->database()['prefix']);
    $connection->setEventDispatcher(new Dispatcher());
    $connection->beginTransaction();
    DB::swap($connection);

    try {
        $check($connection);
    } finally {
        DB::clearResolvedInstance('db');
        $connection->rollBack();
    }
}

it('returns the same 32 hexadecimal digits that it stores for a new consent', function (): void {
    checkGrantTransaction(static function (MySqlConnection $connection): void {
        // This method does not use the BookStack account check.
        $store = (new ReflectionClass(GrantStore::class))->newInstanceWithoutConstructor();
        $id = $store->newAuthorization(42, 'client');

        expect($id)->toMatch('/^[0-9a-f]{32}$/D')
            ->and($connection->table(Schema::AUTHORIZATIONS)->where('id', $id)->value('id'))->toBe($id);
    });
});

// Exercise the row decoder directly. MySQL normalizes the column types before the driver reads them.
it('reads an active grant and returns a list of string scopes', function (string|bool $revoked, ?string $userId, int $expected): void {
    $row = (object) [
        'revoked' => $revoked,
        'user_id' => $userId,
        'client_id' => 'client',
        'scopes' => '{"first":"read","other":7,"last":"write"}',
        'expires_at' => '2099-01-01 00:00:00',
    ];

    $grant = (new ReflectionMethod(GrantStore::class, 'usable'))->invoke(null, $row);

    expect($grant)->toEqual(new StoredGrant($expected, 'client', ['read', 'write'], ''));
})->with([
    'string columns' => ['0', '42', 42],
    'boolean flag and missing account' => [false, null, 0],
]);

it('refuses a missing grant', function (): void {
    expect((new ReflectionMethod(GrantStore::class, 'usable'))->invoke(null, null))->toBeNull();
});

it('refuses a grant at its exact expiry time', function (): void {
    $expiry = '2099-01-01 00:00:00';
    $row = (object) ['revoked' => 0, 'expires_at' => $expiry, 'user_id' => 42];
    Carbon::setTestNow(Carbon::parse($expiry));

    try {
        expect((new ReflectionMethod(GrantStore::class, 'usable'))->invoke(null, $row))->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});

it('deletes orphan authorizations in batches of 1000 keys', function (): void {
    checkGrantTransaction(static function (MySqlConnection $connection): void {
        $connection->table(Schema::AUTHORIZATIONS)->delete();
        $connection->table(Schema::AUTHORIZATIONS)->insert(array_map(static fn (int $id): array => [
            'id' => sprintf('%032x', $id),
            'client_id' => 'client',
            'user_id' => 42,
        ], range(1, 1001)));
        // The rows that stay after each delete statement give the size of each batch.
        $remaining = [];
        $connection->listen(static function (QueryExecuted $query) use ($connection, &$remaining): void {
            if (str_starts_with($query->sql, 'delete') && str_contains($query->sql, Schema::AUTHORIZATIONS)) {
                $remaining[] = $connection->table(Schema::AUTHORIZATIONS)->count();
            }
        });

        expect(ExpiredGrants::purge()[Schema::AUTHORIZATIONS])->toBe(1001)
            ->and($remaining)->toBe([1, 0]);
    });
});

it('purges the codes that expire at the time that Carbon gives', function (): void {
    checkGrantTransaction(static function (MySqlConnection $connection): void {
        $connection->table(Schema::AUTH_CODES)->delete();
        $grant = ['user_id' => 42, 'client_id' => 'client', 'scopes' => '[]', 'resource' => '', 'revoked' => 0];
        $connection->table(Schema::AUTH_CODES)->insert([
            ['id' => 'expired', 'expires_at' => '2099-01-01 00:00:00'] + $grant,
            ['id' => 'usable', 'expires_at' => '2099-01-01 00:00:01'] + $grant,
        ]);
        Carbon::setTestNow(Carbon::parse('2099-01-01 00:00:00'));

        try {
            expect(ExpiredGrants::purge()[Schema::AUTH_CODES])->toBe(1)
                ->and($connection->table(Schema::AUTH_CODES)->pluck('id')->all())->toBe(['usable']);
        } finally {
            Carbon::setTestNow();
        }
    });
});
