<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;

it('maps the page cycle and search tools to their native routes', function (): void {
    $entries = array_map(static fn (CatalogEntry $entry): array => [
        'tool' => $entry->operation->toolName,
        'route' => $entry->operation->method . ' ' . $entry->operation->path,
        'scope' => $entry->scope,
        'readOnlyHint' => $entry->readOnly,
        'destructiveHint' => $entry->destructive,
    ], Catalog::entries());

    expect($entries)->toBe([
        ['tool' => 'bookstack_pages_list', 'route' => 'GET pages', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_read', 'route' => 'GET pages/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_create', 'route' => 'POST pages', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_update', 'route' => 'PUT pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_pages_delete', 'route' => 'DELETE pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_search', 'route' => 'GET search', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
    ]);
});

it('finds a tool of the catalog and nothing else', function (): void {
    expect(Catalog::find('bookstack_pages_create')?->scope)->toBe(Scopes::WRITE)
        ->and(Catalog::find('bookstack_users_delete'))->toBeNull();
});

it('publishes the read and write scopes with a description', function (): void {
    expect(array_keys(Scopes::DESCRIPTIONS))->toBe(['mcp:read', 'mcp:write'])
        ->and(Scopes::READ)->toBe('mcp:read')
        ->and(Scopes::WRITE)->toBe('mcp:write');
});
