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
use stdClass;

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
        $refusal = $this->refuseArguments($arguments);

        if ($refusal !== null) {
            return Response::error($refusal);
        }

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

        $operation = $this->entry->operation;
        $format = $operation->exportFormat;
        $mimeType = $format?->binaryMimeType();

        // A PDF or ZIP export of a page gives a link. Only pages have this link.
        if ($format !== null && $mimeType !== null && str_starts_with($operation->path, 'pages/')) {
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

        // A PDF or ZIP export of a chapter or a book gives the file in Base64.
        if ($mimeType !== null && is_string($result->data)) {
            return Response::make(Response::text('Decode the base64 field in structuredContent to save the export.'))
                ->withStructuredContent([
                    'mimeType' => $mimeType,
                    'size' => strlen($result->data),
                    'sha256' => hash('sha256', $result->data),
                    'base64' => base64_encode($result->data),
                ]);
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
     * required ones must be present, and each value must have its type. The
     * items of a list and the properties of an object follow their schema.
     * A JSON object is a stdClass and a JSON list is a PHP list.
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

            if (!is_array($property) || (!is_string($type) && !is_array($type))) {
                return sprintf('The tool has no "%s" argument.', $name);
            }

            $typeLabel = is_string($type) ? $type : implode(' or ', array_filter($type, is_string(...)));

            if (!self::hasType($value, $type)) {
                return sprintf('The "%s" argument must be of type %s.', $name, $typeLabel);
            }

            if (!self::matches($value, $property)) {
                return sprintf('The "%s" argument must be of type %s with the items or properties of its schema.', $name, $typeLabel);
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function matches(mixed $value, array $schema): bool
    {
        if (!self::hasType($value, $schema['type'] ?? null)) {
            return false;
        }

        if (is_array($value)) {
            $items = $schema['items'] ?? null;

            if (!is_array($items)) {
                return true;
            }

            foreach ($value as $item) {
                if (!self::matches($item, $items)) {
                    return false;
                }
            }

            return true;
        }

        if (!$value instanceof stdClass) {
            return true;
        }

        $value = get_object_vars($value);
        $minimum = $schema['minProperties'] ?? 0;

        if (is_int($minimum) && count($value) < $minimum) {
            return false;
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $additional = $schema['additionalProperties'] ?? true;

        foreach ($required as $name) {
            if ((is_string($name) || is_int($name)) && !array_key_exists($name, $value)) {
                return false;
            }
        }

        foreach ($value as $name => $item) {
            $property = $properties[$name] ?? $additional;

            if ($property === false || (is_array($property) && !self::matches($item, $property))) {
                return false;
            }
        }

        return true;
    }

    private static function hasType(mixed $value, mixed $type): bool
    {
        if (is_array($type)) {
            foreach ($type as $one) {
                if (self::hasType($value, $one)) {
                    return true;
                }
            }

            return false;
        }

        return match ($type) {
            'null' => $value === null,
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'object' => $value instanceof stdClass,
            'array' => is_array($value),
            default => false,
        };
    }
}
