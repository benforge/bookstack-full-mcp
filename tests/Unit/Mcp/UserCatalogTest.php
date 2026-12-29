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

it('tells the client to check the ownership recipient, and what a missing recipient does', function (): void {
    expect(Catalog::find('bookstack_users_delete')?->description)
        ->toContain('Check that this other account exists before you delete')
        ->toContain('A migrate_ownership_id that matches no account does not stop the deletion.')
        ->toContain('The content then has no owner (its owned_by value is null), as without migrate_ownership_id.');
});

it('tells the client that a failed update can already have removed the roles, without a log entry', function (): void {
    expect(Catalog::find('bookstack_users_update')?->description)
        ->toContain('If an update fails, for example with a role that does not exist, BookStack can already have removed the previous roles of the account')
        ->toContain('the audit log has no entry')
        ->toContain('Read the roles of the account again after an error.');
});

it('names the right and the scope that each account tool needs', function (string $tool): void {
    expect(Catalog::find($tool)?->description)->toContain('mcp:admin', 'Manage users');
})->with(['bookstack_users_list', 'bookstack_users_read', 'bookstack_users_create']);
