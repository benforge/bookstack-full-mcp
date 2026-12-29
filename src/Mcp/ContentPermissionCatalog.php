<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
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
        ];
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
            'owner_id' => $schema->integer()->description('The user ID of the new owner.'),
            'role_permissions' => $schema->array()->items($schema->object([
                'role_id' => $schema->integer()->required(),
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
