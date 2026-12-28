<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\BookStack\ExportTransferFailed;
use BookStackFullMcp\BookStack\FileTransferFailed;
use BookStackFullMcp\BookStack\FileUpload;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\BookStack\ImageContent;
use BookStackFullMcp\Tools\ToolRegistry;
use DomainException;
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

        return $this->call($request);
    }

    private function call(Request $request): Response|ResponseFactory
    {
        try {
            $result = $this->registry->call($this->name(), $this->withUploads($request->all()));
        } catch (DomainException | ExportTransferFailed | FileTransferFailed $exception) {
            return Response::error($exception->getMessage());
        }

        if (!$result instanceof GatewayResult) {
            throw new LogicException('The BookStack gateway returned no result.');
        }

        if ($result->status >= 400) {
            return Response::error(sprintf('BookStack returned HTTP %d: %s', $result->status, $result->message()));
        }

        return $this->entry->operation->export?->format->isFile() === true
            ? self::exportLink($result)
            : self::formatPayload($result);
    }

    /**
     * Decodes each file argument before the call, so that BookStack gets no
     * request for a file that the module refuses. A null file argument stays
     * null: BookStack reads it as a request to remove the file.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function withUploads(array $arguments): array
    {
        foreach ($this->entry->uploads as $name) {
            if (($arguments[$name] ?? null) !== null) {
                $arguments[$name] = FileUpload::fromArgument($arguments[$name]);
            }
        }

        return $arguments;
    }

    private static function formatPayload(GatewayResult $result): Response|ResponseFactory
    {
        if ($result->data instanceof ImageContent) {
            return Response::image($result->data->file->bytes, $result->data->mimeType);
        }

        if (is_array($result->data) && $result->data !== []) {
            /** @var array<string, mixed> $data */
            $data = $result->data;

            return Response::structured($data);
        }

        return Response::text($result->status === 204 ? 'Done.' : (is_string($result->data) ? $result->data : ''));
    }

    private static function exportLink(GatewayResult $result): Response
    {
        if ($result->status === 204) {
            return Response::error('BookStack has no export link for this page.');
        }

        if ($result->status !== 200 || !is_string($result->data) || $result->data === '') {
            return Response::error('The BookStack export did not complete.');
        }

        return Response::text(sprintf(
            "Open this link in a web browser that is signed in to BookStack with an account that can export this content:\n%s",
            $result->data,
        ));
    }
}
