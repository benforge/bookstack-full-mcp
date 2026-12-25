<?php

declare(strict_types=1);

use BookStackFullMcp\Http\AuthorizeController;
use Pest\Preset;

arch('PHP preset', function (): void {
    (new Preset())->php();
});

arch('Security preset', function (): void {
    (new Preset())->security()->ignoring('unserialize');

    // Only the consent controller restores an allowlisted request from the session.
    expect('unserialize')->toOnlyBeUsedIn(AuthorizeController::class);
});

arch('OAuth is independent of the MCP server')
    ->expect('BookStackFullMcp\OAuth')
    ->not->toUse('BookStackFullMcp\Mcp');

arch('Tools do not depend on HTTP adapters')
    ->expect('BookStackFullMcp\Tools')
    ->not->toUse('BookStackFullMcp\Http');

arch('BookStack routing does not depend on OAuth')
    ->expect('BookStackFullMcp\BookStack')
    ->not->toUse('BookStackFullMcp\OAuth');

arch('The MCP server does not depend on installation')
    ->expect('BookStackFullMcp\Mcp')
    ->not->toUse('BookStackFullMcp\Console');
