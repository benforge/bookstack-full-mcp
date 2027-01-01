<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\ToolFamilies;

function entryNamed(string $toolName): BookStackFullMcp\Mcp\CatalogEntry
{
    $entry = Catalog::find($toolName);
    assert($entry !== null);

    return $entry;
}

it('names the two access families and the REST resources of the catalog', function (): void {
    expect(ToolFamilies::names())->toBe([
        'admin', 'attachments', 'audit-log', 'books', 'chapters', 'comments', 'content-permissions',
        'docs.json', 'image-gallery', 'imports', 'my-account', 'pages', 'recycle-bin', 'revisions', 'roles',
        'search', 'shelves', 'system', 'tags', 'users', 'write',
    ]);
});

it('puts each tool in its resource family and in the access family of its scope', function (string $tool, array $families): void {
    expect(ToolFamilies::disables(entryNamed($tool), ['unlisted']))->toBeFalse();

    foreach (ToolFamilies::names() as $family) {
        expect(ToolFamilies::disables(entryNamed($tool), [$family]))->toBe(in_array($family, $families, true));
    }
})->with([
    'a read tool' => ['bookstack_pages_list', ['pages']],
    'a write tool' => ['bookstack_pages_create', ['pages', 'write']],
    'a tool of a path with a segment after the resource' => ['bookstack_chapters_export_html', ['chapters']],
    'an admin tool of a resource' => ['bookstack_users_list', ['users', 'admin']],
    'an admin tool without a resource list' => ['bookstack_audit_log_list', ['audit-log', 'admin']],
    'a read tool without a REST route' => ['bookstack_my_account_read', ['my-account']],
    'a write tool without a REST route' => ['bookstack_content_permissions_choices_list', ['content-permissions', 'write']],
]);

it('disables a tool that belongs to at least one listed family', function (): void {
    $disabled = array_values(array_filter(
        Catalog::entries(),
        static fn ($entry): bool => ToolFamilies::disables($entry, ['users', 'write']),
    ));
    $enabled = array_values(array_filter(
        Catalog::entries(),
        static fn ($entry): bool => ! ToolFamilies::disables($entry, ['users', 'write']),
    ));

    expect(count($disabled))->toBe(38)
        ->and(count($enabled))->toBe(54)
        ->and(array_unique(array_map(static fn ($entry): bool => $entry->scope === 'mcp:write' || str_starts_with($entry->operation->path, 'users'), $disabled)))->toBe([true])
        ->and(array_unique(array_map(static fn ($entry): bool => $entry->scope === 'mcp:write' || str_starts_with($entry->operation->path, 'users'), $enabled)))->toBe([false]);
});

it('keeps every tool when no family is listed', function (): void {
    foreach (Catalog::entries() as $entry) {
        expect(ToolFamilies::disables($entry, []))->toBeFalse();
    }
});
