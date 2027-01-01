<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Unit\OAuth\ScopeReach;

it('describes content read, content write and admin access, in this order', function (): void {
    expect(array_keys(Scopes::descriptions()))->toBe([Scopes::READ, Scopes::WRITE, 'mcp:admin']);
});

it('names on the consent page every item type, action and destination of a scope', function (string $scope): void {
    $words = [...ScopeReach::families($scope), ...ScopeReach::actions($scope), ...ScopeReach::destinations($scope)];
    expect(ScopeReach::families($scope))->not->toBeEmpty("The catalog must have tools for {$scope}.");

    foreach ($words as $word) {
        expect(Scopes::descriptions()[$scope])->toMatch('/\b' . preg_quote($word, '/') . '\b/i', "The {$scope} description must name {$word}.");
    }
})->with(array_keys(Scopes::descriptions()));

it('gives each action of a scope exactly its catalog item types in the first sentence of the consent text', function (string $scope): void {
    expect(ScopeReach::errors($scope, Scopes::descriptions()[$scope]))->toBe([]);
})->with(array_keys(Scopes::descriptions()));

it('rejects a consent text that gives an action an item type that its catalog tools do not have', function (string $scope, string $search, string $replace, string ...$named): void {
    $text = str_replace($search, $replace, Scopes::descriptions()[$scope]);
    expect($text)->not->toBe(Scopes::descriptions()[$scope], "The {$scope} description must contain \"{$search}\".");

    $naming = array_filter(
        ScopeReach::errors($scope, $text),
        static fn (string $error): bool => array_filter($named, static fn (string $word): bool => preg_match('/\b' . $word . '\b/', $error) !== 1) === [],
    );

    expect($naming)->not->toBeEmpty('An error must name ' . implode(' and ', $named) . '.');
})->with([
    'move given to tags, an item type of another scope' => [Scopes::WRITE, 'move pages, chapters, and attachments', 'move pages, chapters, attachments, and tags', 'move', 'tags'],
    'export given to widgets, an item type outside the catalog' => [Scopes::READ, 'export pages, chapters, and books', 'export pages, chapters, books, and widgets', 'widgets'],
    'export given to attachments, an item type of the same scope' => [Scopes::READ, 'export pages, chapters, and books', 'export pages, chapters, books, and attachments', 'export', 'attachments'],
    'export given to shelves, an item type of the same scope' => [Scopes::READ, 'export pages, chapters, and books', 'export pages, chapters, books, and shelves', 'export', 'shelves'],
]);

it('keeps the linking words of a consent text out of the catalog actions and item types', function (): void {
    $scopes = array_unique(array_map(static fn (CatalogEntry $entry): string => $entry->scope, Catalog::entries()));
    $catalog = array_merge(...array_map(static fn (string $scope): array => [...ScopeReach::actions($scope), ...ScopeReach::families($scope)], array_values($scopes)));

    expect(array_values(array_intersect(ScopeReach::LINKING_WORDS, $catalog)))->toBe([]);
});

it('reaches every tool of the catalog from the action that starts its title', function (CatalogEntry $entry): void {
    $reached = array_filter(
        ScopeReach::familiesByAction($entry->scope),
        static fn (array $families, string $action): bool => preg_match('/^' . preg_quote($action, '/') . '\b/i', $entry->title) === 1
            && array_filter($families, static fn (string $family): bool => ScopeReach::family($entry) === $family) !== [],
        ARRAY_FILTER_USE_BOTH,
    );

    expect($reached)->not->toBeEmpty("The scope reach must include {$entry->operation->toolName}.");
})->with(static fn (): array => array_column(array_map(static fn (CatalogEntry $entry): array => [$entry->operation->toolName, $entry], Catalog::entries()), 1, 0));

/**
 * The deletion tools of the catalog by tool name.
 *
 * @return array<string, CatalogEntry>
 */
function catalogDeletions(): array
{
    $deletions = [];

    foreach (Catalog::entries() as $entry) {
        if ($entry->operation->method === 'DELETE') {
            $deletions[$entry->operation->toolName] = $entry;
        }
    }

    return $deletions;
}

it('has deletion tools that send the content to a destination and deletion tools that delete it permanently', function (): void {
    $permanent = array_filter(catalogDeletions(), static fn (CatalogEntry $entry): bool => str_contains($entry->description, 'permanently'));

    expect(array_keys($permanent))->toBe(['bookstack_attachments_delete', 'bookstack_comments_delete', 'bookstack_images_delete', 'bookstack_revisions_delete', 'bookstack_recycle_bin_purge', 'bookstack_imports_delete', 'bookstack_users_delete', 'bookstack_roles_delete'])
        ->and(count(catalogDeletions()))->toBeGreaterThan(count($permanent));
});

it('tells on the consent page what happens to the content of each deletion tool of the catalog', function (CatalogEntry $entry): void {
    // The item of "Delete a page" is "page".
    $item = strtolower((string) preg_replace('/^.* /', '', $entry->title));
    $fates = [...ScopeReach::destinations($entry->scope), 'permanently'];
    $fate = array_values(array_filter($fates, static fn (string $fate): bool => str_contains(strtolower($entry->description), $fate === 'permanently' ? $fate : 'to the ' . $fate)));
    expect($fate)->toHaveCount(1, "The description of {$entry->operation->toolName} must give one destination of its scope, or say permanently.");

    // The sentences of the consent text that give the fate of a deleted item of this type,
    // for example "A deleted page goes to ..." or "BookStack permanently deletes comments."
    $split = preg_split('/(?<=\.) /', Scopes::descriptions()[$entry->scope]);
    $sentences = array_filter(
        is_array($split) ? $split : [],
        static fn (string $sentence): bool => preg_match('/\b(?:deleted\b.*\b' . preg_quote($item, '/') . '|deletes\b.*\b' . preg_quote($item, '/') . 's)\b/i', $sentence) === 1
            && array_filter($fates, static fn (string $one): bool => str_contains(strtolower($sentence), $one)) !== [],
    );
    expect($sentences)->not->toBeEmpty("The {$entry->scope} description must tell what happens to a deleted {$item}.");

    foreach ($sentences as $sentence) {
        foreach ($fates as $one) {
            expect(str_contains(strtolower($sentence), $one))->toBe($one === $fate[0], "The {$entry->scope} description gives the wrong fate to a deleted {$item}: {$sentence}");
        }
    }
})->with(static fn (): array => catalogDeletions());

it('explains recycle bin access and permanent deletion on the consent page', function (): void {
    expect(Scopes::descriptions()[Scopes::READ])->toContain('recycle bin items')
        ->and(Scopes::descriptions()[Scopes::WRITE])->toContain('restore and purge recycle bin items', 'permanently deletes items and their contents')
        ->and(Catalog::find('bookstack_recycle_bin_purge')?->description)->toContain('permanently', 'contents');
});

it('explains import access, runs and permanent deletion on the consent page', function (): void {
    expect(Scopes::descriptions()[Scopes::READ])->toContain('and imports')
        ->and(Scopes::descriptions()[Scopes::WRITE])->toContain('upload, run, and delete imports', 'adds its content to BookStack and removes the import', 'permanently deletes imports and their ZIP files');
});

it('explains who can change access and what an empty role list does', function (): void {
    expect(Scopes::descriptions()[Scopes::READ])->toContain('read content permissions')
        ->and(Scopes::descriptions()[Scopes::WRITE])->toContain('update content permissions', 'owner', 'remove access')
        ->and(Catalog::find('bookstack_content_permissions_update')?->description)->toContain('remove access', 'pages', 'empty', 'role_permissions');
});

it('reserves admin access for a separate request after discovery', function (): void {
    expect(Scopes::initial())->toBe(['mcp:read', 'mcp:write']);
});

it('explains the sensitive data and immediate permission changes covered by admin consent', function (): void {
    expect(Scopes::descriptions()['mcp:admin'])->toContain(
        'audit log',
        'IP addresses',
        'email addresses of accounts',
        'permissions and members of roles',
        'permanently deletes roles',
        'permissions of roles and accounts',
        'your own account',
        'immediately',
    );
});

it('presents the accounts, roles and members that the client can see as depending on the BookStack permissions and the operation', function (): void {
    $description = Scopes::descriptions()['mcp:admin'];

    expect($description)->toContain('Depending on the BookStack permissions of your account and the operation, the client can see the email addresses of accounts, and the permissions and members of roles.')
        ->and($description)->not->toContain('The client sees')
        ->and($description)->not->toContain('always');
});

it('tells that admin access can give the Admin role to any account and can remove your own right to manage accounts and roles', function (): void {
    expect(Scopes::descriptions()['mcp:admin'])->toContain(
        'It can give the Admin role to any account, including your own.',
        'Your account can lose its own right to manage accounts and roles.',
    );
});

it('states each admin action once, and all of them in one sentence', function (): void {
    $text = Scopes::descriptions()['mcp:admin'];
    $actions = ['list', 'read', 'create', 'update', 'delete'];

    foreach ($actions as $action) {
        expect(preg_match_all('/\b' . $action . '\b/i', $text))->toBe(1, "The admin description must state {$action} once.");
    }

    $stating = array_filter(
        (array) preg_split('/(?<=\.) /', $text),
        static fn (mixed $sentence): bool => is_string($sentence) && preg_match('/\b(' . implode('|', $actions) . ')\b/i', $sentence) === 1,
    );

    expect($stating)->toHaveCount(1)
        ->and($text)->not->toContain('create, change');
});

it('tells on the consent page that the choices and the change of permissions and owner depend on the BookStack permissions of the account', function (): void {
    expect(Scopes::descriptions()[Scopes::WRITE])->toContain('Depending on the BookStack permissions of your account, the client can list the names of the accounts and roles to choose, and change the owner and the permissions of an item.')
        ->and(Scopes::descriptions()[Scopes::WRITE])->not->toContain('The client can see the names of accounts and roles');
});
