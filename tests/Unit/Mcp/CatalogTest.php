<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;

it('maps the page cycle, exports, chapter, book and shelf cycles and search tools to their native routes', function (): void {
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
        ['tool' => 'bookstack_pages_export_html', 'route' => 'GET pages/{id}/export/html', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_markdown', 'route' => 'GET pages/{id}/export/markdown', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_pdf', 'route' => 'GET pages/{id}/export/pdf', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_plaintext', 'route' => 'GET pages/{id}/export/plaintext', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_zip', 'route' => 'GET pages/{id}/export/zip', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_list', 'route' => 'GET chapters', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_read', 'route' => 'GET chapters/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_create', 'route' => 'POST chapters', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_update', 'route' => 'PUT chapters/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_chapters_delete', 'route' => 'DELETE chapters/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_books_list', 'route' => 'GET books', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_read', 'route' => 'GET books/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_create', 'route' => 'POST books', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_update', 'route' => 'PUT books/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_books_delete', 'route' => 'DELETE books/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_shelves_list', 'route' => 'GET shelves', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_read', 'route' => 'GET shelves/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_create', 'route' => 'POST shelves', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_update', 'route' => 'PUT shelves/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_shelves_delete', 'route' => 'DELETE shelves/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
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
