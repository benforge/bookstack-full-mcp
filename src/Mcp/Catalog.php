<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The closed registry of the 0.1 path: one read and one creation of a page.
 * It is the single source of tools/list and tools/call.
 */
final class Catalog
{
    /**
     * @return list<CatalogEntry>
     */
    public static function entries(): array
    {
        return [
            new CatalogEntry(
                new Operation('bookstack_pages_read', 'GET', 'pages/{id}'),
                'Read a page',
                'Read one BookStack page with the rights of the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_create', 'POST', 'pages'),
                'Create a page',
                'Create one BookStack page in a book or a chapter, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'book_id' => $schema->integer()->description('The ID of the parent book. Give this or chapter_id.'),
                    'chapter_id' => $schema->integer()->description('The ID of the parent chapter. Give this or book_id.'),
                    'name' => $schema->string()->description('The page name.')->required(),
                    'html' => $schema->string()->description('The page content as HTML. Give this or markdown.'),
                    'markdown' => $schema->string()->description('The page content as Markdown. Give this or html.'),
                ],
            ),
        ];
    }

    public static function find(string $toolName): ?CatalogEntry
    {
        foreach (self::entries() as $entry) {
            if ($entry->operation->toolName === $toolName) {
                return $entry;
            }
        }

        return null;
    }
}
