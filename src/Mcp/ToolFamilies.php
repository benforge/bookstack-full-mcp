<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;

/**
 * The families of tools that the administrator of the instance can disable.
 * A tool belongs to the family of its REST resource, which is the first
 * segment of its path, and to "write" or "admin" when its scope is
 * mcp:write or mcp:admin. The path of an account lookup has no REST route. The catalog gives the names: no second list.
 */
final class ToolFamilies
{
    /**
     * @return list<string> the names of all families, in alphabetical order
     */
    public static function names(): array
    {
        $names = [];

        foreach (Catalog::entries() as $entry) {
            $names[] = self::resource($entry);
            $names[] = self::access($entry);
        }

        $names = array_unique(array_filter($names, is_string(...)));
        sort($names);

        return $names;
    }

    /**
     * @param list<string> $disabled the names of the disabled families
     */
    public static function disables(CatalogEntry $entry, array $disabled): bool
    {
        return in_array(self::resource($entry), $disabled, true) || in_array(self::access($entry), $disabled, true);
    }

    private static function resource(CatalogEntry $entry): string
    {
        return explode('/', $entry->operation->path)[0];
    }

    private static function access(CatalogEntry $entry): ?string
    {
        return match ($entry->scope) {
            Scopes::WRITE => 'write',
            Scopes::ADMIN => 'admin',
            default => null,
        };
    }
}
