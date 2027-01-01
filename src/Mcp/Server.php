<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Tools\ToolRegistry;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server as McpServer;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\Methods\Discover;
use Laravel\Mcp\Server\Methods\Initialize;
use Laravel\Mcp\Server\Methods\Listen;
use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\Methods\Ping;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP server of the module, on the Laravel MCP transport. It negotiates
 * 2026-07-28 with server/discover and the handshake versions, 2025-11-25 and
 * 2025-06-18 among them, with initialize.
 */
final class Server extends McpServer
{
    protected string $name = 'BookStack Full MCP';

    protected string $version = '1.0.0';

    protected string $instructions = 'Tools act on BookStack with the rights of the signed-in account.';

    private readonly JsonArguments $arguments;

    /**
     * @param list<string> $disabledFamilies the tool families that this instance does not expose
     */
    public function __construct(Transport $transport, private readonly array $disabledFamilies = [])
    {
        parent::__construct($transport);
        $this->capabilities = [
            self::CAPABILITY_TOOLS => ['listChanged' => false],
        ];

        /*
         * The methods of the declared capabilities and of the protocol only. Laravel MCP
         * also maps the methods of the prompts, resources and completions capabilities.
         * The module does not declare them, so these methods answer "Method not found".
         */
        $this->methods = [
            'tools/list' => ListTools::class,
            'tools/call' => CallTool::class,
            'server/discover' => Discover::class,
            'initialize' => Initialize::class,
            'ping' => Ping::class,
            'subscriptions/listen' => Listen::class,
        ];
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

    public static function serve(Request $request): Response
    {
        $disabled = Container::getInstance()->make(DataFolder::class)->settings()->disabledToolFamilies;
        $transport = new HttpTransport($request);
        (new self($transport, $disabled))->start();

        return $transport->run();
    }

    protected function boot(): void
    {
        $entries = array_filter(
            Catalog::entries(),
            fn (CatalogEntry $entry): bool => ! ToolFamilies::disables($entry, $this->disabledFamilies),
        );
        $registry = new ToolRegistry(
            Container::getInstance()->make(RoutingGateway::class),
            ...array_map(static fn (CatalogEntry $entry) => $entry->operation, $entries),
        );

        $arguments = $this->arguments;
        $this->tools = array_map(static fn (CatalogEntry $entry): CatalogTool => new CatalogTool($entry, $registry, $arguments), $entries);

        // Some clients do not follow nextCursor. Raise the Laravel MCP limit
        // when the listed tools need more than one tools/list page.
        $catalogSize = count($entries);
        $this->maxPaginationLength = max($this->maxPaginationLength, $catalogSize);
        $this->defaultPaginationLength = min(max($this->defaultPaginationLength, $catalogSize), $this->maxPaginationLength);
    }

    /**
     * Refuses a call to a tool of a disabled family with its own message,
     * before the tool reaches BookStack. The tool is not in the tool list.
     *
     * @return iterable<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException
     */
    protected function runMethodHandle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        $name = $request->params['name'] ?? null;
        $entry = $request->method === 'tools/call' && is_string($name) ? Catalog::find($name) : null;

        if ($entry instanceof CatalogEntry && ToolFamilies::disables($entry, $this->disabledFamilies)) {
            throw new JsonRpcException(
                'Tool [' . $name . '] is disabled on this BookStack instance.',
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
            );
        }

        return parent::runMethodHandle($request, $context);
    }
}
