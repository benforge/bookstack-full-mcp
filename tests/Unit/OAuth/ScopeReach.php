<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Unit\OAuth;

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;

/**
 * What a scope lets a client do, as the tool catalog gives it. A text that
 * describes a scope to a person must name each of these words.
 */
final class ScopeReach
{
    /**
     * The tool families of the scope: the first segment of each BookStack
     * route, for example "pages", "search" or "tags".
     *
     * @return list<string>
     */
    public static function families(string $scope): array
    {
        return self::unique(array_map(
            static fn (CatalogEntry $entry): string => explode('/', $entry->operation->path)[0],
            self::entries($scope),
        ));
    }

    /**
     * The actions of the scope: the first word of each tool title, for example
     * "list", "export" or "delete". The word "move" is an action too when a
     * tool description says that the tool moves an item.
     *
     * @return list<string>
     */
    public static function actions(string $scope): array
    {
        $actions = [];

        foreach (self::entries($scope) as $entry) {
            $actions[] = strtolower(explode(' ', $entry->title)[0]);

            if (preg_match('/\bmove\b/i', $entry->description) === 1) {
                $actions[] = 'move';
            }
        }

        return self::unique($actions);
    }

    /**
     * The places where the tools of the scope send content: the words after
     * "to the" in a description that starts with "Send", for example the
     * "recycle bin" of a deletion.
     *
     * @return list<string>
     */
    public static function destinations(string $scope): array
    {
        $destinations = [];

        foreach (self::entries($scope) as $entry) {
            if (preg_match('/^Send .+? to the ([a-z ]+?)[.,]/i', $entry->description, $match) === 1) {
                $destinations[] = strtolower($match[1]);
            }
        }

        return self::unique($destinations);
    }

    /** @return list<CatalogEntry> */
    private static function entries(string $scope): array
    {
        return array_values(array_filter(Catalog::entries(), static fn (CatalogEntry $entry): bool => $entry->scope === $scope));
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function unique(array $words): array
    {
        return array_values(array_unique($words));
    }
}
