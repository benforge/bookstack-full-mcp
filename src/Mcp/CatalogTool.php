<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStack\Entities\Models\Page;
use BookStackFullMcp\BookStack\ExportTransferFailed;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\Identity;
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

        $arguments = $request->all();
        $refusal = $this->refuseArguments($arguments);

        if ($refusal !== null) {
            return Response::error($refusal);
        }

        try {
            $result = $this->registry->call($this->name(), $arguments);
        } catch (ExportTransferFailed $exception) {
            return Response::error($exception->getMessage());
        }

        if (!$result instanceof GatewayResult) {
            throw new LogicException('The BookStack gateway returned no result.');
        }

        if ($result->status >= 400) {
            return Response::error(sprintf('BookStack returned HTTP %d: %s', $result->status, $result->message()));
        }

        $format = $this->entry->operation->exportFormat;

        if ($format?->isFile() === true) {
            // Only a complete export gives a link: HTTP 200 with the body that
            // ExportTransfer read and checked.
            if ($result->status !== 200 || !is_string($result->data)) {
                return Response::error('The BookStack export did not complete.');
            }

            // The export above succeeded with the rights of the account and
            // within the byte limit. The client gets a link to the native web
            // export, not the bytes. BookStack checks the browser session again.
            $page = is_int($arguments['id'] ?? null) ? Page::query()->find($arguments['id']) : null;

            // A draft has no native web export route.
            if (!$page instanceof Page || $page->draft) {
                return Response::error('BookStack has no export link for this page.');
            }

            return Response::text(sprintf(
                "Open this link in a web browser that is signed in to BookStack with an account that can export the page:\n%s",
                $page->getUrl('/export/' . $format->value),
            ));
        }

        if (is_array($result->data) && $result->data !== []) {
            /** @var array<string, mixed> $data */
            $data = $result->data;

            return Response::structured($data);
        }

        return Response::text($result->status === 204 ? 'Done.' : (is_string($result->data) ? $result->data : ''));
    }

    /**
     * The schema of the tool is closed: every argument must be declared, the
     * required ones must be present, and each value must have its type.
     *
     * @param array<array-key, mixed> $arguments
     */
    private function refuseArguments(array $arguments): ?string
    {
        $schema = $this->toArray()['inputSchema'];
        $properties = (array) ($schema['properties'] ?? []);
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        foreach ($required as $name) {
            if (is_string($name) && !array_key_exists($name, $arguments)) {
                return sprintf('The "%s" argument is required.', $name);
            }
        }

        foreach ($arguments as $name => $value) {
            $property = $properties[$name] ?? null;
            $type = is_array($property) ? ($property['type'] ?? null) : null;

            if ($type === null) {
                return sprintf('The tool has no "%s" argument.', $name);
            }

            $valid = match ($type) {
                'integer' => is_int($value),
                'string' => is_string($value),
                'object' => self::isFilterMap($value),
                default => false,
            };

            if (!$valid) {
                return sprintf('The "%s" argument must be of type %s.', $name, is_string($type) ? $type : 'unknown');
            }
        }

        return null;
    }

    private static function isFilterMap(mixed $value): bool
    {
        // The MCP decoder gives the same empty array for {} and [].
        if (!is_array($value) || $value === []) {
            return false;
        }

        foreach ($value as $key => $filter) {
            if (!is_string($key) || !is_scalar($filter)) {
                return false;
            }
        }

        return true;
    }
}
