<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogArguments;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\Mcp\CatalogTool;
use BookStackFullMcp\Mcp\JsonArguments;
use BookStackFullMcp\Tools\ToolRegistry;
use Illuminate\Container\Container;

function catalogToolForSchema(string $name): CatalogTool
{
    $entry = Catalog::find('bookstack_' . $name) ?? throw new LogicException($name);
    return catalogToolForEntry($entry);
}

function catalogToolForEntry(CatalogEntry $entry): CatalogTool
{
    $registry = new ToolRegistry(new RoutingGateway(Container::getInstance()), $entry->operation);

    return new CatalogTool($entry, $registry, new JsonArguments());
}

it('publishes the input fields and required arguments for each tool', function (string $name, array $fields, array $required): void {
    $schema = catalogToolForSchema($name)->toArray()['inputSchema'];

    expect(array_keys((array) $schema['properties']))->toEqualCanonicalizing($fields)
        ->and($schema['required'] ?? [])->toEqualCanonicalizing($required);
})->with([
    ['attachments_create', ['uploaded_to', 'name', 'file', 'link'], ['uploaded_to', 'name']],
    ['attachments_update', ['id', 'uploaded_to', 'name', 'file', 'link'], ['id']],
    ['chapters_create', ['book_id', 'name', 'description', 'description_html', 'tags'], ['book_id', 'name']],
    ['chapters_update', ['id', 'book_id', 'name', 'description', 'description_html', 'tags'], ['id']],
    ['images_create', ['type', 'uploaded_to', 'name', 'image'], ['type', 'uploaded_to', 'image']],
    ['images_update', ['id', 'name', 'image'], ['id']],
    ['books_update', ['id', 'name', 'description', 'description_html', 'tags', 'image', 'default_template_id'], ['id']],
    ['shelves_update', ['id', 'name', 'description', 'description_html', 'tags', 'image', 'books'], ['id']],
    ['pages_create', ['book_id', 'chapter_id', 'name', 'html', 'markdown', 'tags'], ['name']],
    ['pages_update', ['id', 'book_id', 'chapter_id', 'name', 'html', 'markdown', 'tags'], ['id']],
    ['pages_append', ['id', 'revision_count', 'changelog', 'content'], ['id', 'revision_count', 'changelog', 'content']],
    ['tags_names', ['count', 'offset', 'sort', 'filter'], []],
    ['audit_log_list', ['count', 'offset', 'sort', 'filter'], []],
    ['tags_values_for_name', ['name', 'count', 'offset', 'sort', 'filter'], ['name']],
]);

it('checks the item types in each list argument', function (): void {
    $shelf = catalogToolForSchema('shelves_update')->toArray()['inputSchema'];
    $page = catalogToolForSchema('pages_update')->toArray()['inputSchema'];

    expect(CatalogArguments::refusal(['id' => 1, 'books' => [2, 3]], $shelf))->toBeNull()
        ->and(CatalogArguments::refusal(['id' => 1, 'books' => [2, '3']], $shelf))->toBe('The "books" argument must be of type array with the items or properties of its schema.')
        ->and(CatalogArguments::refusal(['id' => 1, 'tags' => [(object) ['name' => 'Guide']]], $page))->toBeNull()
        ->and(CatalogArguments::refusal(['id' => 1, 'tags' => [(object) ['value' => 'Guide']]], $page))->toBe('The "tags" argument must be of type array with the items or properties of its schema.');
});

/** @param array<array-key, mixed> $schema */
function expectCatalogListItems(array $schema, string $path): void
{
    if (in_array('array', (array) ($schema['type'] ?? []), true)) {
        expect($schema['items'] ?? null)->toBeArray($path);
    }

    foreach ($schema as $key => $value) {
        if (is_array($value)) {
            expectCatalogListItems($value, $path . '.' . $key);
        }
    }
}

it('publishes an item schema for every list in the catalog', function (): void {
    foreach (Catalog::entries() as $entry) {
        $tool = catalogToolForEntry($entry);
        expectCatalogListItems($tool->toArray()['inputSchema'], $tool->name());
    }
});
