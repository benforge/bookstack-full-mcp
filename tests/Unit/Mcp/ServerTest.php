<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\Server;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Transport\HttpTransport;

it('gives the whole catalog on the first tools/list page and limits each page to the catalog size', function (): void {
    $container = Container::getInstance();
    $container->instance(RoutingGateway::class, new RoutingGateway($container));

    try {
        $server = new Server(new HttpTransport(Request::create('/mcp', 'POST')));
        $server->start();
        $context = $server->createContext();
    } finally {
        $container->forgetInstance(RoutingGateway::class);
    }

    expect(count(Catalog::entries()))->toBe(57)
        ->and($context->defaultPaginationLength)->toBe(57)
        ->and($context->perPage())->toBe(57)
        ->and($context->maxPaginationLength)->toBe(57)
        ->and($context->perPage(100))->toBe(57);
});
