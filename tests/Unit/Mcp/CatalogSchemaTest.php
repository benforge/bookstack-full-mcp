<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogArguments;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\Mcp\CatalogTool;
use BookStackFullMcp\Mcp\JsonArguments;
use BookStackFullMcp\Tools\ToolRegistry;
use BookStackFullMcp\Tests\Http\Support\Json;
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
    ['chapters_create', ['book_id', 'name', 'description', 'description_html', 'tags', 'default_template_id', 'priority'], ['book_id', 'name']],
    ['chapters_update', ['id', 'book_id', 'name', 'description', 'description_html', 'tags', 'default_template_id', 'priority'], ['id']],
    ['images_create', ['type', 'uploaded_to', 'name', 'image'], ['type', 'uploaded_to', 'image']],
    ['images_update', ['id', 'name', 'image'], ['id']],
    ['books_update', ['id', 'name', 'description', 'description_html', 'tags', 'image', 'default_template_id'], ['id']],
    ['shelves_update', ['id', 'name', 'description', 'description_html', 'tags', 'image', 'books'], ['id']],
    ['pages_create', ['book_id', 'chapter_id', 'name', 'html', 'markdown', 'tags', 'changelog', 'priority'], ['name']],
    ['pages_update', ['id', 'book_id', 'chapter_id', 'name', 'html', 'markdown', 'tags', 'changelog', 'priority'], ['id']],
    ['pages_append', ['id', 'revision_count', 'changelog', 'content'], ['id', 'revision_count', 'changelog', 'content']],
    ['tags_names', ['count', 'offset', 'sort', 'filter'], []],
    ['audit_log_list', ['count', 'offset', 'sort', 'filter'], []],
    ['users_list', ['count', 'offset', 'sort', 'filter'], []],
    ['users_read', ['id'], ['id']],
    ['users_create', ['name', 'email', 'external_auth_id', 'language', 'password', 'roles', 'send_invite'], ['name', 'email']],
    ['users_update', ['id', 'name', 'email', 'external_auth_id', 'language', 'password', 'roles'], ['id']],
    ['users_delete', ['id', 'migrate_ownership_id'], ['id']],
    ['tags_values_for_name', ['name', 'count', 'offset', 'sort', 'filter'], ['name']],
    ['system_read', [], []],
    ['api_docs_read', [], []],
    ['my_account_read', [], []],
    ['content_permissions_choices_list', ['search'], []],
]);

it('publishes an empty input object, closed to any argument, for the tools without input', function (string $name): void {
    $schema = catalogToolForSchema($name)->toArray()['inputSchema'];

    expect(json_encode($schema, JSON_THROW_ON_ERROR))->toBe('{"type":"object","properties":{},"additionalProperties":false}');
})->with(['system_read', 'api_docs_read', 'my_account_read']);

it('refuses an argument of a tool without input before BookStack', function (string $name): void {
    $schema = catalogToolForSchema($name)->toArray()['inputSchema'];

    expect(CatalogArguments::refusal([], $schema))->toBeNull()
        ->and(CatalogArguments::refusal(['unexpected' => true], $schema))->toBe('The tool has no "unexpected" argument.');
})->with(['system_read', 'api_docs_read', 'my_account_read']);

it('checks the item types in each list argument', function (): void {
    $shelf = catalogToolForSchema('shelves_update')->toArray()['inputSchema'];
    $page = catalogToolForSchema('pages_update')->toArray()['inputSchema'];

    expect(CatalogArguments::refusal(['id' => 1, 'books' => [2, 3]], $shelf))->toBeNull()
        ->and(CatalogArguments::refusal(['id' => 1, 'books' => [2, '3']], $shelf))->toBe('The "books" argument must be of type array with the items or properties of its schema.')
        ->and(CatalogArguments::refusal(['id' => 1, 'tags' => [(object) ['name' => 'Guide']]], $page))->toBeNull()
        ->and(CatalogArguments::refusal(['id' => 1, 'tags' => [(object) ['value' => 'Guide']]], $page))->toBe('The "name" field is required in the "tags" argument.')
        ->and(CatalogArguments::refusal(['id' => 1, 'tags' => [(object) ['name' => 'Guide', 'other' => 'x']]], $page))->toBe('The "tags" argument must be of type array with the items or properties of its schema.');
});

it('refuses a value outside the enum of the schema and lists the allowed values', function (string $tool, array $arguments, string $name, string $allowed): void {
    $schema = catalogToolForSchema($tool)->toArray()['inputSchema'];

    expect(CatalogArguments::refusal($arguments, $schema))
        ->toBe(sprintf('The "%s" argument must be one of: %s.', $name, $allowed));
})->with([
    'a path' => ['content_permissions_read', ['contentType' => 'book/12', 'contentId' => 1], 'contentType', 'page, chapter, book, bookshelf'],
    'an unknown type' => ['content_permissions_read', ['contentType' => 'unknown', 'contentId' => 1], 'contentType', 'page, chapter, book, bookshelf'],
    'another case' => ['content_permissions_update', ['contentType' => 'Book', 'contentId' => 1], 'contentType', 'page, chapter, book, bookshelf'],
    'an import parent' => ['imports_run', ['id' => 1, 'parent_type' => 'shelf', 'parent_id' => 2], 'parent_type', 'book, chapter'],
]);

it('accepts each value of the enum of the schema', function (string $type): void {
    $schema = catalogToolForSchema('content_permissions_read')->toArray()['inputSchema'];

    expect(CatalogArguments::refusal(['contentType' => $type, 'contentId' => 1], $schema))->toBeNull();
})->with(['page', 'chapter', 'book', 'bookshelf']);

it('names the missing field of an incomplete nested value', function (string $name, array $value, string $field): void {
    $schema = catalogToolForSchema('content_permissions_update')->toArray()['inputSchema'];
    $arguments = ['contentType' => 'book', 'contentId' => 1, $name => json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR)];

    expect(CatalogArguments::refusal($arguments, $schema))
        ->toBe(sprintf('The "%s" field is required in the "%s" argument.', $field, $name));
})->with([
    'role without an ID' => ['role_permissions', [['view' => true, 'create' => true, 'update' => true, 'delete' => true]], 'role_id'],
    'role without a flag' => ['role_permissions', [['role_id' => 2, 'view' => true, 'create' => true, 'update' => true]], 'delete'],
    'second role without a flag' => ['role_permissions', [['role_id' => 2, 'view' => true, 'create' => true, 'update' => true, 'delete' => true], ['role_id' => 3]], 'view'],
    'fallback without inheriting' => ['fallback_permissions', ['view' => true], 'inheriting'],
]);

it('keeps the generic refusal for a nested value of a wrong type', function (): void {
    $schema = catalogToolForSchema('content_permissions_update')->toArray()['inputSchema'];
    $role = (object) ['role_id' => 'x', 'view' => true, 'create' => true, 'update' => true, 'delete' => true];

    expect(CatalogArguments::refusal(['contentType' => 'book', 'contentId' => 1, 'role_permissions' => [$role]], $schema))
        ->toBe('The "role_permissions" argument must be of type array with the items or properties of its schema.');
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

it('describes the role fields and the immediate effect of replacing permissions', function (): void {
    foreach (['roles_create', 'roles_update'] as $name) {
        $fields = Json::array(catalogToolForSchema($name)->toArray(), 'inputSchema.properties');
        expect(Json::get($fields, 'display_name.minLength'))->toBe(3)
            ->and(Json::get($fields, 'display_name.maxLength'))->toBe(180)
            ->and(Json::get($fields, 'description.maxLength'))->toBe(180)
            ->and(Json::get($fields, 'external_auth_id.maxLength'))->toBe(180)
            ->and(Json::get($fields, 'permissions.items.type'))->toBe('string');
    }

    expect(Json::string(catalogToolForSchema('roles_update')->toArray(), 'description'))
        ->toContain('permissions', 'replaces the full list', 'ignores unknown', 'immediately', 'every account', 'signed-in account');
});

it('tells what the permissions list does when a role is created', function (): void {
    $fields = Json::array(catalogToolForSchema('roles_create')->toArray(), 'inputSchema.properties');

    expect(Json::string($fields, 'permissions.description'))
        ->toContain('A new role that has no list gets no permissions.')
        ->toContain('Omit this list on update to keep the current permissions.');
});

it('tells the client how the search of the permission choices reads its text', function (): void {
    $tool = catalogToolForSchema('content_permissions_choices_list')->toArray();

    expect(Json::string($tool, 'description'))->toContain('The search removes the spaces at the start and end of the text. In the text, % matches zero or more characters and _ matches exactly one character. The text 0 gives the first 20 accounts without a filter.')
        ->and(Json::string($tool, 'inputSchema.properties.search.description'))->toBe('A part of the account name. The search removes the spaces at the start and end. % matches zero or more characters and _ matches exactly one character. Omit it, or give 0, for the first 20 accounts.');
});
