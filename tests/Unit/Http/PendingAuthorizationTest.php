<?php

declare(strict_types=1);

use BookStackFullMcp\Http\PendingAuthorization;

it('rejects a pending authorization with a malformed query entry', function (mixed $query): void {
    expect(PendingAuthorization::fromSession(['query' => $query, 'resource' => 'https://wiki.test/mcp', 'redirect_uri' => 'https://client.test/callback']))->toBeNull();
})->with([
    'numeric key' => [[0 => 'code']],
    'nested value' => [['scope' => ['mcp:read']]],
]);
