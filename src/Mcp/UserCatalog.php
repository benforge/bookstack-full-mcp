<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The five BookStack account tools. Each one needs the admin scope. */
final class UserCatalog
{
    private const string NEEDS = 'Requires mcp:admin and the Manage users permission in BookStack.';

    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('users', 'account', scope: Scopes::ADMIN);

        return [
            $tools->listing('accounts', '{"email:like": "%@example.com"}', 'List BookStack accounts with their email addresses, external_auth_id, last activity time and avatar URL. ' . self::NEEDS . ' Sort by id, name, slug, email, external_auth_id, created_at, updated_at or last_activity_at. Filter by id, name, slug, email, external_auth_id or updated_at.'),
            $tools->read('Read one BookStack account with its email address, external_auth_id, last activity time, avatar URL and roles. ' . self::NEEDS),
            $tools->create('Create a BookStack account. ' . self::NEEDS . ' BookStack never returns the password. With send_invite, BookStack emails an invitation.', static fn (JsonSchema $schema): array => [
                'name' => $schema->string()->min(1)->max(100)->description('The account name.')->required(),
                'email' => $schema->string()->description('The email address. No other account can use it.')->required(),
                ...self::fields($schema),
                'send_invite' => $schema->boolean()->description('Send an invitation email to the address. Omit this argument for no invitation.'),
            ]),
            $tools->update('Update a BookStack account. ' . self::NEEDS . ' Omit each field you want to keep. This tool can give the administrator role to any account, including the signed-in account. Changes to roles and permissions take effect immediately, on the next request of the account. If an update fails, for example with a role that does not exist, BookStack can already have removed the previous roles of the account, and the audit log has no entry. Read the roles of the account again after an error.', static fn (JsonSchema $schema): array => [
                'name' => $schema->string()->min(1)->max(100)->description('The new account name.'),
                'email' => $schema->string()->description('The new email address. No other account can use it.'),
                ...self::fields($schema),
            ]),
            $tools->delete('Delete a BookStack account permanently. ' . self::NEEDS . ' Give migrate_ownership_id to make that account the new owner of the content that the deleted account owns. Check that this other account exists before you delete: BookStack looks for it after the deletion. A migrate_ownership_id that matches no account does not stop the deletion. The content then has no owner (its owned_by value is null), as without migrate_ownership_id. BookStack refuses to delete the last administrator and the guest account. It does not refuse to delete the signed-in account.', static fn (JsonSchema $schema): array => [
                'migrate_ownership_id' => $schema->integer()->description('The ID of the account that becomes the owner of the content of the deleted account. Check that this account exists first. Omit it to leave this content without an owner.'),
            ]),
        ];
    }

    /** @return array<string, Type> */
    private static function fields(JsonSchema $schema): array
    {
        return [
            'external_auth_id' => $schema->string()->description('The ID that an external sign-in system gives to this account.'),
            'language' => $schema->string()->max(15)->description('The language code of the account, for example en.'),
            'password' => $schema->string()->description('The sign-in password, with at least 8 characters.'),
            'roles' => $schema->array()->items($schema->integer())->description('The role IDs of the account. On an update, this list replaces all roles. Omit it to keep the roles.'),
        ];
    }
}
