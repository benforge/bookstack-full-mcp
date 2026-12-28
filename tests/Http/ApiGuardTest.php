<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('refuses to call BookStack when the "api" guard is not the API token guard', function (): void {
    // The test theme gives the "api" guard the session driver for this marker.
    $name = 'bsfm-http-session-api-guard ' . bin2hex(random_bytes(6));
    $response = Mcp::callTool(OAuth::token('writer', OAuth::WRITE)->accessToken, 'bookstack_books_create', ['name' => $name]);

    expect(Json::get(Mcp::result($response), 'isError'))->toBeTrue()
        ->and(Database::rows('entities', ['type' => 'book', 'name' => $name]))->toBe([]);
});
