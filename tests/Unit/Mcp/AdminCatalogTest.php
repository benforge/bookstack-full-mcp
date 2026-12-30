<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;

it('gives the same prerequisite sentence to the audit log, account and role tools', function (string $tool, string $rights): void {
    expect(Catalog::find($tool)?->description)
        ->toContain('Requires mcp:read and mcp:admin, and the ' . $rights . ' in BookStack.');
})->with([
    ['bookstack_audit_log_list', 'Manage app settings and Manage users permissions'],
    ['bookstack_users_list', 'Manage users permission'],
    ['bookstack_users_read', 'Manage users permission'],
    ['bookstack_users_create', 'Manage users permission'],
    ['bookstack_users_update', 'Manage users permission'],
    ['bookstack_users_delete', 'Manage users permission'],
    ['bookstack_roles_list', 'Manage roles & role permissions permission'],
    ['bookstack_roles_read', 'Manage roles & role permissions permission'],
    ['bookstack_roles_create', 'Manage roles & role permissions permission'],
    ['bookstack_roles_update', 'Manage roles & role permissions permission'],
    ['bookstack_roles_delete', 'Manage roles & role permissions permission'],
]);

it('names the account in each title of the account tools', function (): void {
    $titles = array_map(
        static fn (string $action): ?string => Catalog::find('bookstack_users_' . $action)?->title,
        ['list', 'read', 'create', 'update', 'delete'],
    );

    expect($titles)->toBe(['List accounts', 'Read an account', 'Create an account', 'Update an account', 'Delete an account']);
});
