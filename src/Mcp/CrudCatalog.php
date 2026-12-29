<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\PageAction;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** Builds the five standard tools for a BookStack resource. */
final readonly class CrudCatalog
{
    public function __construct(private string $path, private string $entity, private ?string $route = null) {}

    public function listing(string $items, string $filterExample): CatalogEntry
    {
        return new CatalogEntry(
            $this->operation('list', 'GET'),
            'List ' . $this->path,
            'List BookStack ' . $this->path . ' visible to the signed-in account.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'count' => $schema->integer()->description('The maximum number of ' . $items . ' to return.'),
                'offset' => $schema->integer()->description('The number of ' . $items . ' to skip.'),
                'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
                'filter' => $schema->object()->description('BookStack filters, for example ' . $filterExample . '. Omit this argument for no filter.'),
            ],
        );
    }

    public function read(string $description): CatalogEntry
    {
        return new CatalogEntry(
            $this->operation('read', 'GET', true),
            'Read ' . $this->named(),
            $description,
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: $this->id(...),
        );
    }

    /**
     * @param Closure(JsonSchema): array<string, Type> $fields
     * @param list<string> $uploads
     */
    public function create(string $description, Closure $fields, array $uploads = []): CatalogEntry
    {
        return new CatalogEntry(
            $this->operation('create', 'POST'),
            'Create ' . $this->named(),
            $description,
            Scopes::WRITE,
            readOnly: false,
            destructive: false,
            schema: $fields,
            uploads: $uploads,
        );
    }

    /**
     * @param Closure(JsonSchema): array<string, Type> $fields
     * @param list<string> $uploads
     */
    public function update(string $description, Closure $fields, array $uploads = []): CatalogEntry
    {
        return new CatalogEntry(
            $this->operation('update', 'PUT', true),
            'Update ' . $this->named(),
            $description,
            Scopes::WRITE,
            readOnly: false,
            destructive: true,
            schema: fn (JsonSchema $schema): array => [...$this->id($schema), ...$fields($schema)],
            uploads: $uploads,
        );
    }

    /** @param Closure(JsonSchema): array<string, Type> $fields */
    public function pagePart(PageAction $action, string $title, string $description, Closure $fields): CatalogEntry
    {
        $read = $action->reads();

        return new CatalogEntry(
            $this->operation($action->value, $read ? 'GET' : 'PUT', true, $action),
            $title,
            $description,
            $read ? Scopes::READ : Scopes::WRITE,
            readOnly: $read,
            destructive: !$read,
            schema: fn (JsonSchema $schema): array => [...$this->id($schema), ...$fields($schema)],
        );
    }

    /**
     * A tool that takes only the item ID. A GET tool reads, any other tool
     * changes the item. The suffix ends the route, for example "/changes".
     */
    public function onItem(string $action, string $method, string $title, string $description, string $suffix = ''): CatalogEntry
    {
        $read = $method === 'GET';

        return new CatalogEntry(
            new Operation('bookstack_' . $this->path . '_' . $action, $method, ($this->route ?? $this->path) . '/{id}' . $suffix),
            $title,
            $description,
            $read ? Scopes::READ : Scopes::WRITE,
            readOnly: $read,
            destructive: !$read,
            schema: $this->id(...),
        );
    }

    public function delete(string $description): CatalogEntry
    {
        return new CatalogEntry(
            $this->operation('delete', 'DELETE', true),
            'Delete ' . $this->named(),
            $description,
            Scopes::WRITE,
            readOnly: false,
            destructive: true,
            schema: $this->id(...),
        );
    }

    /** The entity with its indefinite article, for example "an attachment". */
    private function named(): string
    {
        return (in_array($this->entity[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ') . $this->entity;
    }

    /** @return array<string, Type> */
    private function id(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The ' . $this->entity . ' ID.')->required()];
    }

    private function operation(string $action, string $method, bool $withId = false, ?PageAction $pageAction = null): Operation
    {
        return new Operation('bookstack_' . $this->path . '_' . $action, $method, ($this->route ?? $this->path) . ($withId ? '/{id}' : ''), pageAction: $pageAction);
    }
}
