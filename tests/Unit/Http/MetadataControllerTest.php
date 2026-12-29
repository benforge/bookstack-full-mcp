<?php

declare(strict_types=1);

use BookStackFullMcp\Http\MetadataController;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\View\ViewServiceProvider;

it('advertises only the initial scopes in both metadata documents', function (): void {
    $previous = Container::getInstance();
    $app = new Application();

    try {
        $app->instance('config', new Repository(['app' => ['url' => 'https://wiki.test'], 'view' => ['paths' => []]]));
        $app->instance('request', Request::create('https://wiki.test'));
        $app->register(FilesystemServiceProvider::class);
        $app->register(ViewServiceProvider::class);
        $controller = new MetadataController();

        foreach ([$controller->protectedResource(), $controller->authorizationServer()] as $document) {
            expect($document->getData(true))->toHaveKey('scopes_supported', ['mcp:read', 'mcp:write']);
        }
    } finally {
        Container::setInstance($previous);
    }
});
