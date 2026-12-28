<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Tools\ToolRegistry;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Laravel\Mcp\Server as McpServer;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\Methods\Discover;
use Laravel\Mcp\Server\Methods\Initialize;
use Laravel\Mcp\Server\Methods\Listen;
use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\Methods\Ping;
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

    protected string $version = '0.2.0';

    protected string $instructions = 'Tools act on BookStack with the rights of the signed-in account.';

    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];

    /**
     * The methods of the declared capabilities and of the protocol only. Laravel MCP
     * also maps the methods of the prompts, resources and completions capabilities.
     * The module does not declare them, so these methods answer "Method not found".
     */
    protected array $methods = [
        'tools/list' => ListTools::class,
        'tools/call' => CallTool::class,
        'server/discover' => Discover::class,
        'initialize' => Initialize::class,
        'ping' => Ping::class,
        'subscriptions/listen' => Listen::class,
    ];

    private readonly JsonArguments $arguments;

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);
        $this->arguments = new JsonArguments();
    }

    /**
     * Keeps the JSON objects and lists of the tool arguments apart, before
     * Laravel MCP decodes the message to PHP arrays.
     */
    public function handle(string $rawMessage): void
    {
        $this->arguments->read($rawMessage);

        parent::handle($rawMessage);
    }

    protected function boot(): void
    {
        $entries = Catalog::entries();
        $registry = new ToolRegistry(
            Container::getInstance()->make(RoutingGateway::class),
            ...array_map(static fn (CatalogEntry $entry) => $entry->operation, $entries),
        );

        $arguments = $this->arguments;
        $this->tools = array_map(static fn (CatalogEntry $entry): CatalogTool => new CatalogTool($entry, $registry, $arguments), $entries);

        // Some clients do not follow nextCursor. Raise the Laravel MCP limit
        // when the catalog needs more than one tools/list page.
        $catalogSize = count($entries);
        $this->maxPaginationLength = max($this->maxPaginationLength, $catalogSize);
        $this->defaultPaginationLength = min(max($this->defaultPaginationLength, $catalogSize), $this->maxPaginationLength);
    }

    public static function serve(Request $request): Response
    {
        $transport = new HttpTransport($request);
        (new self($transport))->start();

        return $transport->run();
    }
}
