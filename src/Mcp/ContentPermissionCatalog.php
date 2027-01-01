<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\AccountLookup;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

final class ContentPermissionCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $path = 'content-permissions/{contentType}/{contentId}';

        return [
            new CatalogEntry(
                new Operation('bookstack_content_permissions_read', 'GET', $path),
                'Read content permissions',
                'Read the owner, role overrides and fallback permissions set on one item. This does not show inherited rights. You need permission to manage permissions on the item.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: self::target(...),
            ),
            new CatalogEntry(
                new Operation('bookstack_content_permissions_update', 'PUT', $path),
                'Update content permissions',
                'Read the permissions first. Changes can remove access to a book, its chapters and their pages. An empty role_permissions list removes all role overrides on this item. Omit each setting you want to keep. You need permission to manage permissions on the item.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: self::update(...),
            ),
            self::choices(),
        ];
    }

    private static function choices(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_content_permissions_choices_list', 'GET', 'content-permissions/choices', accountLookup: AccountLookup::PermissionChoices),
            'List roles and accounts to choose',
            'List the roles and accounts that you can use in a permission change, with their ID and name only: every role except Admin, sorted by name, and at most 20 accounts, sorted by name. Give search to find accounts whose name contains a text. The search removes the spaces at the start and end of the text. In the text, % matches zero or more characters and _ matches exactly one character. The text 0 gives the first 20 accounts without a filter. Use a role ID as role_id and an account ID as owner_id. You need permission to manage permissions on your own items or on all items, or to manage users.',
            Scopes::WRITE,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'search' => $schema->string()->description('A part of the account name. The search removes the spaces at the start and end. % matches zero or more characters and _ matches exactly one character. Omit it, or give 0, for the first 20 accounts.'),
            ],
        );
    }

    /** @return array<string, Type> */
    private static function target(JsonSchema $schema): array
    {
        return [
            'contentType' => $schema->string()->enum(['page', 'chapter', 'book', 'bookshelf'])->description('Use bookshelf for a shelf.')->required(),
            'contentId' => $schema->integer()->description('The ID of the item.')->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function update(JsonSchema $schema): array
    {
        return [
            ...self::target($schema),
            'owner_id' => $schema->integer()->description('The user ID of the new owner. Find it with bookstack_content_permissions_choices_list.'),
            'role_permissions' => $schema->array()->items($schema->object([
                'role_id' => $schema->integer()->description('The role ID. Find it with bookstack_content_permissions_choices_list.')->required(),
                ...self::flags($schema, true),
            ])->withoutAdditionalProperties())->description('Replace all role overrides. Include every role override to keep.'),
            'fallback_permissions' => $schema->object([
                'inheriting' => $schema->boolean()->required(),
                ...self::flags($schema, false),
            ])->withoutAdditionalProperties()->nullable()->description('For roles without an override, set inheriting to true or send null to inherit. If false, supply view, create, update and delete.'),
        ];
    }

    /** @return array<string, Type> */
    private static function flags(JsonSchema $schema, bool $required): array
    {
        return [
            'view' => $schema->boolean()->required($required),
            'create' => $schema->boolean()->required($required),
            'update' => $schema->boolean()->required($required),
            'delete' => $schema->boolean()->required($required),
        ];
    }
}
