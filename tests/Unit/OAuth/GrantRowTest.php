<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\GrantRow;
use BookStackFullMcp\OAuth\StoredGrant;
use Illuminate\Support\Carbon;

/*
 * The rows of the code and token tables in each form that a database driver
 * can give. MySQL normalizes the column types before the driver reads them,
 * so the HTTP checks cannot give the other forms.
 */

it('reads an active grant and returns a list of string scopes', function (string|bool $revoked, ?string $userId, int $expected): void {
    $row = (object) [
        'revoked' => $revoked,
        'user_id' => $userId,
        'client_id' => 'client',
        'scopes' => '{"first":"read","other":7,"last":"write"}',
        'expires_at' => '2099-01-01 00:00:00',
    ];

    expect(GrantRow::usable($row))->toEqual(new StoredGrant($expected, 'client', ['read', 'write'], ''));
})->with([
    'string columns' => ['0', '42', 42],
    'boolean flag and missing account' => [false, null, 0],
]);

it('refuses a missing grant', function (): void {
    expect(GrantRow::usable(null))->toBeNull();
});

it('refuses a grant at its exact expiry time', function (): void {
    $expiry = '2099-01-01 00:00:00';
    $row = (object) ['revoked' => 0, 'expires_at' => $expiry, 'user_id' => 42];
    Carbon::setTestNow(Carbon::parse($expiry));

    try {
        expect(GrantRow::usable($row))->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});
