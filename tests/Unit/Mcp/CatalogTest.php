<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\BookStackGateway;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\ExpectedCatalog;
use BookStackFullMcp\Tools\AccountLookup;
use BookStackFullMcp\Tools\ToolRegistry;

it('maps every tool of the catalog to its native route, scope and hints', function (): void {
    $entries = array_map(static fn (CatalogEntry $entry): array => [
        'tool' => $entry->operation->toolName,
        'route' => $entry->operation->method . ' ' . $entry->operation->path,
        'scope' => $entry->scope,
        'readOnlyHint' => $entry->readOnly,
        'destructiveHint' => $entry->destructive,
    ], Catalog::entries());

    expect($entries)->toBe(ExpectedCatalog::ENTRIES);
});

it('has 85 unique milestone routes including all 11 page and search routes from 0.1', function (): void {
    $routes = array_map(
        static fn (CatalogEntry $entry): string => $entry->operation->method . ' ' . $entry->operation->path,
        array_values(array_filter(Catalog::entries(), static fn (CatalogEntry $entry): bool => $entry->operation->accountLookup === null)),
    );

    $original = [
        'GET pages', 'GET pages/{id}', 'POST pages', 'PUT pages/{id}', 'DELETE pages/{id}', 'GET search',
        'GET pages/{id}/export/html', 'GET pages/{id}/export/markdown', 'GET pages/{id}/export/pdf',
        'GET pages/{id}/export/plaintext', 'GET pages/{id}/export/zip',
    ];

    expect(array_unique($routes))->toHaveCount(85)
        ->and($routes)->toHaveCount(90)
        ->and(array_diff($original, $routes))->toBe([])
        ->and(array_diff($routes, $original))->toHaveCount(74);
});

it('has exactly two tools without a REST route: the own account and the content permission choices', function (): void {
    $lookups = [];
    foreach (Catalog::entries() as $entry) {
        if ($entry->operation->accountLookup !== null) {
            $lookups[$entry->operation->toolName] = $entry->operation->accountLookup;
        }
    }

    expect($lookups)->toBe([
        'bookstack_content_permissions_choices_list' => AccountLookup::PermissionChoices,
        'bookstack_my_account_read' => AccountLookup::OwnAccount,
    ]);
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
        $formats[$entry->operation->toolName] = $entry->operation->export?->format->value;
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
        ->and(Catalog::find('bookstack_widgets_delete'))->toBeNull();
});

it('defines the read, write and admin scopes with a description', function (): void {
    expect(array_keys(Scopes::descriptions()))->toBe(['mcp:read', 'mcp:write', 'mcp:admin'])
        ->and(Scopes::READ)->toBe('mcp:read')
        ->and(Scopes::WRITE)->toBe('mcp:write')
        ->and(Scopes::ADMIN)->toBe('mcp:admin');
});

it('tells the client which images it can read by URL', function (): void {
    $description = Catalog::find('bookstack_images_read_data_for_url')?->description;
    expect($description)->toContain('gallery', 'drawing', 'cover', 'avatar');
    expect($description)->not->toMatch('/logo/i');
});

it('tells the client that a revision read gives raw_html and markdown as stored, without sanitization', function (): void {
    expect(Catalog::find('bookstack_revisions_read')?->description)->toContain('raw_html', 'markdown', 'as stored', 'not sanitized');
});

it('tells the client the file limit of an import upload, the parent of a run and what a run and a deletion remove', function (): void {
    expect(Catalog::find('bookstack_imports_create')?->description)->toContain('portable ZIP', '1048576 bytes')
        ->and(Catalog::find('bookstack_imports_run')?->description)->toContain('parent_type', 'parent_id', 'removes the import')
        ->and(Catalog::find('bookstack_imports_delete')?->description)->toContain('permanently', 'ZIP file');
});

it('tells the client which rights a run needs for each kind of content in the ZIP file', function (): void {
    expect(Catalog::find('bookstack_imports_run')?->description)
        ->toContain('permission to create each kind of content that the ZIP file holds')
        ->toContain('books', 'chapters', 'pages', 'images', 'attachments')
        ->toContain('in the parent')
        ->toContain('A book import needs All for Create on Chapters if the book has chapters, and Own or All for Create on Pages if the book has pages, directly or in its chapters.');
});

it('declares a gateway result for each step of a tool call', function (string $class, string $method): void {
    expect((string) (new ReflectionMethod($class, $method))->getReturnType())->toBe(GatewayResult::class);
})->with([
    [BookStackGateway::class, 'send'],
    [ToolRegistry::class, 'call'],
]);

it('tells the client which headings appear in a page outline', function (): void {
    expect(Catalog::find('bookstack_pages_outline')?->description)->toContain('levels 1 to 6', 'not nested');
});

it('warns the client that append refuses page includes', function (): void {
    expect(Catalog::find('bookstack_pages_append')?->description)->toContain('Refuse', 'includes', '{{@');
});

it('warns the client that append refuses a link definition that changes the existing Markdown', function (): void {
    expect(Catalog::find('bookstack_pages_append')?->description)
        ->toContain('Refuse a link definition that changes how the existing Markdown appears.');
});

it('warns the client that appending a list item can make the whole list loose', function (): void {
    expect(Catalog::find('bookstack_pages_append')?->description)
        ->toContain('list item', 'loose', 'more space between its items');
    expect(Catalog::find('bookstack_pages_append')?->description)
        ->not->toContain('each item in a paragraph');
});

it('tells the client what a restore does when the parent is still in the recycle bin', function (): void {
    expect(Catalog::find('bookstack_recycle_bin_restore')?->description)
        ->toContain('restore_count 0', 'removes the entry', 'stays deleted', 'Restoring the parent also restores its deleted contents.');
});
