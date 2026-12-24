<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Tools\ToolRegistry;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Laravel\Mcp\Server as McpServer;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP server of the module, on the Laravel MCP transport. It negotiates
 * 2026-07-28 with server/discover and the handshake versions, 2025-11-25 and
 * 2025-06-18 among them, with initialize.
 */
final class Server extends McpServer
{
    protected string $name = 'BookStack Full MCP';

    protected string $version = '0.1.0-dev';

    protected string $instructions = 'Tools act on BookStack with the rights of the signed-in account.';

    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];

    protected function boot(): void
    {
        $entries = Catalog::entries();
        $registry = new ToolRegistry(
            Container::getInstance()->make(RoutingGateway::class),
            ...array_map(static fn (CatalogEntry $entry) => $entry->operation, $entries),
        );

        $this->tools = array_map(static fn (CatalogEntry $entry): CatalogTool => new CatalogTool($entry, $registry), $entries);
    }

    public static function serve(Request $request): Response
    {
        $transport = new HttpTransport($request);
        (new self($transport))->start();

        return $transport->run();
    }
}
