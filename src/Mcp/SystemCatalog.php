<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;

/**
 * The two reads of the BookStack instance that take no argument.
 */
final class SystemCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        return [
            self::read('bookstack_system_read', 'system', 'Read BookStack system details', 'Read the BookStack version, instance ID, application name, logo URL and base URL.'),
            self::read('bookstack_api_docs_read', 'docs.json', 'Read the BookStack API documentation', 'Read the complete BookStack API documentation as JSON.'),
        ];
    }

    private static function read(string $tool, string $path, string $title, string $description): CatalogEntry
    {
        return new CatalogEntry(
            new Operation($tool, 'GET', $path),
            $title,
            $description,
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (): array => [],
        );
    }
}
