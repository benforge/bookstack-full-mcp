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
     * The words that the first sentence of a consent text may use besides the
     * actions and item types of the catalog and the word "and".
     */
    public const array LINKING_WORDS = ['content', 'with', 'your', 'bookstack', 'account'];

    public static function family(CatalogEntry $entry): string
    {
        $path = $entry->operation->path;
        $route = explode('/', $path)[0];
        $names = [
            'image-gallery' => 'images',
            'recycle-bin' => 'recycle bin items',
            'content-permissions' => 'content permissions',
            // This tool gives no content permissions: it lists what a change can use.
            'content-permissions/choices' => 'roles and accounts to choose',
            'audit-log' => 'audit log entries',
            'users' => 'accounts',
            'my-account' => 'your account name',
            'system' => 'system details',
            'docs.json' => 'api documentation',
        ];

        return $names[$path] ?? $names[$route] ?? $route;
    }

    /**
     * The tool families of the scope: the user names for each BookStack
     * route, for example "pages", "search" or "tags".
     *
     * @return list<string>
     */
    public static function families(string $scope): array
    {
        return self::unique(array_merge(...array_values(self::familiesByAction($scope))));
    }

    /**
     * The actions of the scope, for example "list", "export" or "delete".
     *
     * @return list<string>
     */
    public static function actions(string $scope): array
    {
        return array_keys(self::familiesByAction($scope));
    }

    /**
     * The tool families of each action of the scope. The action of a tool is
     * the first word of its title. The word "move" is an action of the tool
     * too when its description says that the tool moves an item.
     *
     * @return array<string, list<string>>
     */
    public static function familiesByAction(string $scope): array
    {
        $reach = [];

        foreach (self::entries($scope) as $entry) {
            $family = self::family($entry);
            $actions = [strtolower(explode(' ', $entry->title)[0])];

            if (preg_match('/\bmove\b/i', $entry->description) === 1) {
                $actions[] = 'move';
            }

            foreach ($actions as $action) {
                $reach[$action][] = $family;
            }
        }

        return array_map(self::unique(...), $reach);
    }

    /**
     * The errors of the first sentence of a text that describes a scope: each
     * word that is not a catalog action, a catalog family, "and" or a linking
     * word, and each difference between the families that the sentence gives
     * to an action and the families of the catalog tools of the scope.
     *
     * @return list<string>
     */
    public static function errors(string $scope, string $text): array
    {
        $catalog = self::familiesByAction($scope);
        $stated = self::familiesByActionIn($text);
        [$actions, $families] = self::catalogWords();
        $errors = array_map(
            static fn (string $word): string => "The {$scope} description uses {$word}, which is not a catalog action, a catalog item type, or a linking word.",
            self::unique(array_diff(self::words($text), $actions, $families, self::LINKING_WORDS, ['and'])),
        );

        foreach (array_keys($stated + $catalog) as $action) {
            foreach (array_diff($stated[$action] ?? [], $catalog[$action] ?? []) as $family) {
                $errors[] = $action === ''
                    ? "The {$scope} description names {$family} without an action."
                    : "The {$scope} description gives {$action} to {$family}, but the catalog has no {$action} tool for {$family}.";
            }

            foreach (array_diff($catalog[$action] ?? [], $stated[$action] ?? []) as $family) {
                $errors[] = "The {$scope} description must give {$action} to {$family}, as the catalog does.";
            }
        }

        return $errors;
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

    /**
     * The tool families that the first sentence of a text gives to each
     * action. Actions and families are those of every scope of the catalog. A
     * run of actions takes the run of families that follows it, for example
     * "list and read pages and books". The word "and" joins the words of a
     * run. Any other word ends the run. A word that names an action and a
     * family, for example "search", gives that family to that action. The
     * families that follow no action are under the empty key.
     *
     * @return array<string, list<string>>
     */
    private static function familiesByActionIn(string $text): array
    {
        [$actions, $families] = self::catalogWords();
        $marks = array_map(static fn (string $word): string => self::mark($word, $actions, $families), self::words($text));
        preg_match_all('/((?:a:[a-z]+;)*)((?:f:[a-z ]+;)+)/', implode('', $marks), $runs, PREG_SET_ORDER);

        $stated = [];

        foreach ($runs as [, $runActions, $runFamilies]) {
            foreach ($runActions === '' ? [''] : self::marked($runActions) as $action) {
                $stated[$action] = [...$stated[$action] ?? [], ...self::marked($runFamilies)];
            }
        }

        return array_map(self::unique(...), $stated);
    }

    /**
     * The mark of a word in a sentence: "a:" before an action, "f:" before a
     * family, nothing for "and", and "|" for any other word.
     *
     * @param list<string> $actions
     * @param list<string> $families
     */
    private static function mark(string $word, array $actions, array $families): string
    {
        if ($word === 'and') {
            return '';
        }

        $mark = (in_array($word, $actions, true) ? "a:{$word};" : '') . (in_array($word, $families, true) ? "f:{$word};" : '');

        return $mark === '' ? '| ' : $mark;
    }

    /** @return list<string> */
    private static function marked(string $marks): array
    {
        preg_match_all('/:([a-z ]+);/', $marks, $words);

        return $words[1];
    }

    /**
     * The actions and the tool families of every scope of the catalog.
     *
     * @return array{list<string>, list<string>}
     */
    private static function catalogWords(): array
    {
        $scopes = self::unique(array_map(static fn (CatalogEntry $entry): string => $entry->scope, Catalog::entries()));

        return [
            self::unique(array_merge(...array_map(self::actions(...), $scopes))),
            self::unique(array_merge(...array_map(self::families(...), $scopes))),
        ];
    }

    /**
     * The words of the first sentence of a text, in lower case.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all('/roles and accounts to choose\b|your account name\b|audit log entries\b|content permissions\b|recycle bin items\b|system details\b|api documentation\b|[a-z]+/', strtolower(explode('. ', $text, 2)[0]), $words);

        return $words[0];
    }

    /** @return list<CatalogEntry> */
    private static function entries(string $scope): array
    {
        return array_values(array_filter(Catalog::entries(), static fn (CatalogEntry $entry): bool => $entry->scope === $scope));
    }

    /**
     * @param array<string> $words
     *
     * @return list<string>
     */
    private static function unique(array $words): array
    {
        return array_values(array_unique($words));
    }
}
