<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;

it('tells the client that an update can give the administrator role, also to the signed-in account', function (): void {
    expect(Catalog::find('bookstack_users_update')?->description)
        ->toContain('mcp:admin', 'Manage users', 'administrator role', 'signed-in account', 'immediately');
});

it('tells the client what migrate_ownership_id does on a delete', function (): void {
    expect(Catalog::find('bookstack_users_delete')?->description)
        ->toContain('mcp:admin', 'Manage users', 'migrate_ownership_id', 'ownership', 'permanently');
});

it('names the right and the scope that each account tool needs', function (string $tool): void {
    expect(Catalog::find($tool)?->description)->toContain('mcp:admin', 'Manage users');
})->with(['bookstack_users_list', 'bookstack_users_read', 'bookstack_users_create']);
