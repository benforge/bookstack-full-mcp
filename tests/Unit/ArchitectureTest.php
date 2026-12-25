<?php

declare(strict_types=1);

use BookStackFullMcp\Http\AuthorizeController;
use Pest\Preset;

arch('PHP preset', function (): void {
    (new Preset())->php();
});

arch('Security preset', function (): void {
    (new Preset())->security();
});

arch('Consent uses the session API for validated requests', function (): void {
    expect(AuthorizeController::class)->not->toUse(['serialize', 'unserialize']);
});

arch('OAuth is independent of the MCP server', function (): void {
    expect('BookStackFullMcp\OAuth')->not->toUse('BookStackFullMcp\Mcp');
});

arch('Tools do not depend on HTTP adapters', function (): void {
    expect('BookStackFullMcp\Tools')->not->toUse('BookStackFullMcp\Http');
});

arch('BookStack routing does not depend on OAuth', function (): void {
    expect('BookStackFullMcp\BookStack')->not->toUse('BookStackFullMcp\OAuth');
});

arch('The MCP server does not depend on installation', function (): void {
    expect('BookStackFullMcp\Mcp')->not->toUse('BookStackFullMcp\Console');
});
