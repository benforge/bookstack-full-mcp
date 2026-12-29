<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

final class RecycleBinCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        return [
            self::listing(),
            new CatalogEntry(
                new Operation('bookstack_recycle_bin_restore', 'PUT', 'recycle-bin/{deletionId}'),
                'Restore a recycle bin item',
                'Restore one item and its contents. Restore the parent first if it is also in the recycle bin. While the parent is there, BookStack gives restore_count 0, removes the entry, and the item stays deleted. Restoring the parent also restores its deleted contents.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: self::deletionId(...),
            ),
            new CatalogEntry(
                new Operation('bookstack_recycle_bin_purge', 'DELETE', 'recycle-bin/{deletionId}'),
                'Purge a recycle bin item',
                'Delete one item and its contents permanently. You cannot restore them after a purge.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: self::deletionId(...),
            ),
        ];
    }

    private static function listing(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_recycle_bin_list', 'GET', 'recycle-bin'),
            'List recycle bin items',
            'List top-level items in the BookStack recycle bin. Use the id of an entry to restore or purge it.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => CatalogFields::listing($schema, 'deletions', '{"deletable_type": "page"}'),
        );
    }

    /** @return array<string, Type> */
    private static function deletionId(JsonSchema $schema): array
    {
        return [
            'deletionId' => $schema->integer()->description('Use the id of the entry from bookstack_recycle_bin_list. Do not use deletable_id.')->required(),
        ];
    }
}
