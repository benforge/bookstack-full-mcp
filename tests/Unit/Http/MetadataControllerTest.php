<?php

declare(strict_types=1);

use BookStackFullMcp\Http\MetadataController;
use Orchestra\Testbench\TestCase;

uses(TestCase::class);

it('advertises only the initial scopes in both metadata documents', function (): void {
    $controller = new MetadataController();

    foreach ([$controller->protectedResource(), $controller->authorizationServer()] as $document) {
        expect($document->getData(true))->toHaveKey('scopes_supported', ['mcp:read', 'mcp:write']);
    }
});
