<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStack\Entities\Models\Page;
use BookStackFullMcp\BookStack\ExportTransferFailed;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\Tools\ExportFormat;
use BookStackFullMcp\Tools\ToolRegistry;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use LogicException;

/**
 * Turns one catalog entry into a Laravel MCP tool. The registry sends the
 * call to BookStack. BookStack errors become tool errors with their status.
 */
final class CatalogTool extends Tool
{
    public function __construct(
        private readonly CatalogEntry $entry,
        private readonly ToolRegistry $registry,
        private readonly JsonArguments $json,
    ) {}

    public function name(): string
    {
        return $this->entry->operation->toolName;
    }

    public function title(): string
    {
        return $this->entry->title;
    }

    public function description(): string
    {
        return $this->entry->description;
    }

    public function schema(JsonSchema $schema): array
    {
        return ($this->entry->schema)($schema);
    }

    /**
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return [
            'readOnlyHint' => $this->entry->readOnly,
            'destructiveHint' => $this->entry->destructive,
        ];
    }

    /**
     * @return array{name: string, title?: string|null, description?: string|null, inputSchema: array<string, mixed>, outputSchema?: array<string, mixed>, annotations?: array<string, mixed>, _meta?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $tool = parent::toArray();
        $input = $tool['inputSchema'] ?? [];
        $input['additionalProperties'] = false;
        $properties = $input['properties'] ?? null;

        if (is_array($properties) && is_array($properties['filter'] ?? null)) {
            $properties['filter']['minProperties'] = 1;
            $properties['filter']['additionalProperties'] = ['type' => ['string', 'number', 'boolean']];
            $input['properties'] = $properties;
        }

        $tool['inputSchema'] = $input;

        return $tool;
    }

    public function handle(): Response|ResponseFactory
    {
        $container = Container::getInstance();
        $request = $container->make('mcp.request');
        $identity = $container->make(Identity::class);

        if (!$request instanceof Request) {
            throw new LogicException('A tool runs only inside an authenticated MCP request.');
        }

        // The MCP middleware refuses a missing scope first. This check keeps
        // the rule next to the call.
        if (!in_array($this->entry->scope, $identity->scopes, true)) {
            return Response::error('The token does not grant the ' . $this->entry->scope . ' scope.');
        }

        // The check reads the arguments as JSON gave them: {} is not [].
        $arguments = $this->json->members();
        $refusal = CatalogArguments::refusal($arguments, $this->toArray()['inputSchema']);

        if ($refusal !== null) {
            return Response::error($refusal);
        }

        return $this->call($request, $arguments['id'] ?? null);
    }

    private function call(Request $request, mixed $id): Response|ResponseFactory
    {
        try {
            $result = $this->registry->call($this->name(), $request->all());
        } catch (ExportTransferFailed $exception) {
            return Response::error($exception->getMessage());
        }

        if (!$result instanceof GatewayResult) {
            throw new LogicException('The BookStack gateway returned no result.');
        }

        if ($result->status >= 400) {
            return Response::error(sprintf('BookStack returned HTTP %d: %s', $result->status, $result->message()));
        }

        return $this->formatResult($result, $id);
    }

    private function formatResult(GatewayResult $result, mixed $id): Response|ResponseFactory
    {
        $operation = $this->entry->operation;
        $format = $operation->exportFormat;
        $mimeType = $format?->binaryMimeType();

        // A PDF or ZIP export of a page gives a link. Only pages have this link.
        if ($format !== null && $mimeType !== null && str_starts_with($operation->path, 'pages/')) {
            return self::pageExportLink($result, $format, $id);
        }

        // A PDF or ZIP export of a chapter or a book gives the file in Base64.
        if ($mimeType !== null && is_string($result->data)) {
            return self::binaryExport($result->data, $mimeType);
        }

        return self::formatPayload($result);
    }

    private static function formatPayload(GatewayResult $result): Response|ResponseFactory
    {
        if (is_array($result->data) && $result->data !== []) {
            /** @var array<string, mixed> $data */
            $data = $result->data;

            return Response::structured($data);
        }

        return Response::text($result->status === 204 ? 'Done.' : (is_string($result->data) ? $result->data : ''));
    }

    private static function pageExportLink(GatewayResult $result, ExportFormat $format, mixed $id): Response
    {
        // Only a complete export gives a link: HTTP 200 with the body that
        // ExportTransfer read and checked.
        if ($result->status !== 200 || !is_string($result->data)) {
            return Response::error('The BookStack export did not complete.');
        }

        // The export above succeeded with the rights of the account and
        // within the byte limit. The client gets a link to the native web
        // export, not the bytes. BookStack checks the browser session again.
        $page = is_int($id) ? Page::query()->find($id) : null;

        // A draft has no native web export route.
        if (!$page instanceof Page || $page->draft) {
            return Response::error('BookStack has no export link for this page.');
        }

        return Response::text(sprintf(
            "Open this link in a web browser that is signed in to BookStack with an account that can export the page:\n%s",
            $page->getUrl('/export/' . $format->value),
        ));
    }

    private static function binaryExport(string $data, string $mimeType): ResponseFactory
    {
        return Response::make(Response::text('Decode the base64 field in structuredContent to save the export.'))
            ->withStructuredContent([
                'mimeType' => $mimeType,
                'size' => strlen($data),
                'sha256' => hash('sha256', $data),
                'base64' => base64_encode($data),
            ]);
    }
}
