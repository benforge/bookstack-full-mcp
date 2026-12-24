<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;

it('maps the page, chapter and book cycles and exports, the shelf cycle and search tools to their native routes', function (): void {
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
        ['tool' => 'bookstack_chapters_export_html', 'route' => 'GET chapters/{id}/export/html', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_markdown', 'route' => 'GET chapters/{id}/export/markdown', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_pdf', 'route' => 'GET chapters/{id}/export/pdf', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_plaintext', 'route' => 'GET chapters/{id}/export/plaintext', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_zip', 'route' => 'GET chapters/{id}/export/zip', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_list', 'route' => 'GET books', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_read', 'route' => 'GET books/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_create', 'route' => 'POST books', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_update', 'route' => 'PUT books/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_books_delete', 'route' => 'DELETE books/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_books_export_html', 'route' => 'GET books/{id}/export/html', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_markdown', 'route' => 'GET books/{id}/export/markdown', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_pdf', 'route' => 'GET books/{id}/export/pdf', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_plaintext', 'route' => 'GET books/{id}/export/plaintext', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_zip', 'route' => 'GET books/{id}/export/zip', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_list', 'route' => 'GET shelves', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_read', 'route' => 'GET shelves/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_create', 'route' => 'POST shelves', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_update', 'route' => 'PUT shelves/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_shelves_delete', 'route' => 'DELETE shelves/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_search', 'route' => 'GET search', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_search_book', 'route' => 'GET search/book/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_search_chapter', 'route' => 'GET search/chapter/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_tags_names', 'route' => 'GET tags/names', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_tags_values_for_name', 'route' => 'GET tags/values-for-name', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
    ]);
});

it('has 40 unique milestone routes including all 11 page and search routes from 0.1', function (): void {
    $routes = array_map(
        static fn (CatalogEntry $entry): string => $entry->operation->method . ' ' . $entry->operation->path,
        Catalog::entries(),
    );

    $original = [
        'GET pages', 'GET pages/{id}', 'POST pages', 'PUT pages/{id}', 'DELETE pages/{id}', 'GET search',
        'GET pages/{id}/export/html', 'GET pages/{id}/export/markdown', 'GET pages/{id}/export/pdf',
        'GET pages/{id}/export/plaintext', 'GET pages/{id}/export/zip',
    ];

    expect(array_unique($routes))->toHaveCount(40)
        ->and($routes)->toHaveCount(40)
        ->and(array_diff($original, $routes))->toBe([])
        ->and(array_diff($routes, $original))->toHaveCount(29);
});

it('finds the search/book/{id} operation', function (): void {
    expect(Catalog::find('bookstack_search_book')?->operation->path)->toBe('search/book/{id}');
});

it('finds the search/chapter/{id} operation', function (): void {
    expect(Catalog::find('bookstack_search_chapter')?->operation->path)->toBe('search/chapter/{id}');
});

it('finds the tags/names operation', function (): void {
    expect(Catalog::find('bookstack_tags_names')?->operation->path)->toBe('tags/names');
});

it('finds the tags/values-for-name operation', function (): void {
    expect(Catalog::find('bookstack_tags_values_for_name')?->operation->path)->toBe('tags/values-for-name');
});

it('gives the export format to each page, chapter and book export, and to no other tool', function (): void {
    $formats = [];
    foreach (Catalog::entries() as $entry) {
        $formats[$entry->operation->toolName] = $entry->operation->exportFormat?->value;
    }

    $expected = [];
    foreach (['pages', 'chapters', 'books'] as $resource) {
        foreach (['html', 'markdown', 'pdf', 'plaintext', 'zip'] as $format) {
            $expected['bookstack_' . $resource . '_export_' . $format] = $format;
        }
    }

    $actual = array_filter($formats, static fn (?string $format): bool => $format !== null);
    ksort($actual);
    ksort($expected);

    expect($actual)->toBe($expected);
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
