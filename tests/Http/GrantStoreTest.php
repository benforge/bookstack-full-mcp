<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The token endpoint refuses a refresh token that it has no row for, and the
 * refused request issues no token.
 */

/**
 * @return array{access: int, refresh: int, authorizations: int}
 */
function grantStoreRowCounts(): array
{
    return [
        'access' => count(Database::rows('full_mcp_access_tokens')),
        'refresh' => count(Database::rows('full_mcp_refresh_tokens')),
        'authorizations' => count(Database::rows('full_mcp_authorizations')),
    ];
}

it('refuses a refresh token that the module never issued, and issues no token', function (): void {
    $before = grantStoreRowCounts();

    $response = OAuth::refresh(bin2hex(random_bytes(40)));

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBe('invalid_grant')
        ->and(Json::get($response->json(), 'hint'))->toBe('The refresh token is unknown, used, revoked or expired.')
        ->and(grantStoreRowCounts())->toBe($before);
});
