<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\Server;
use BookStackFullMcp\Mcp\ToolFamilies;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Transport\HttpTransport;

/**
 * @param list<string> $disabled
 */
function paginationContext(array $disabled): ServerContext
{
    $container = Container::getInstance();
    $container->instance(RoutingGateway::class, new RoutingGateway($container));

    try {
        $server = new Server(new HttpTransport(Request::create('/mcp', 'POST')), $disabled);
        $server->start();

        return $server->createContext();
    } finally {
        $container->forgetInstance(RoutingGateway::class);
    }
}

it('gives the whole catalog on the first tools/list page by raising the Laravel MCP page limit', function (): void {
    $context = paginationContext([]);

    expect(count(Catalog::entries()))->toBe(90)
        ->and($context->defaultPaginationLength)->toBe(90)
        ->and($context->perPage())->toBe(90)
        ->and($context->maxPaginationLength)->toBe(90)
        ->and($context->perPage(100))->toBe(90);
});

it('keeps the default page size when all tool families are disabled', function (): void {
    $context = paginationContext(ToolFamilies::names());

    expect($context->tools())->toBeEmpty()
        ->and($context->defaultPaginationLength)->toBe(15)
        ->and($context->maxPaginationLength)->toBe(50);
});
