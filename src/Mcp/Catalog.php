<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\ExportFormat;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The closed registry for tools/list and tools/call.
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
                new Operation('bookstack_pages_list', 'GET', 'pages'),
                'List pages',
                'List BookStack pages visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'count' => $schema->integer()->description('The maximum number of pages to return.'),
                    'offset' => $schema->integer()->description('The number of pages to skip.'),
                    'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
                    'filter' => $schema->object()->description('BookStack filters, for example {"book_id": 1, "name:like": "%guide%"}. Omit this argument for no filter.'),
                ],
            ),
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
                    'name' => $schema->string()->max(255)->description('The page name.')->required(),
                    'html' => $schema->string()->description('The page content as HTML. Give this or markdown.'),
                    'markdown' => $schema->string()->description('The page content as Markdown. Give this or html.'),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_update', 'PUT', 'pages/{id}'),
                'Update a page',
                'Update the name or the content of one BookStack page in place, with the rights of the signed-in account. The page keeps its ID and its parent.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                    'name' => $schema->string()->min(1)->max(255)->description('The new page name.'),
                    'html' => $schema->string()->description('The new page content as HTML.'),
                    'markdown' => $schema->string()->description('The new page content as Markdown.'),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_pages_delete', 'DELETE', 'pages/{id}'),
                'Delete a page',
                'Send one BookStack page to the recycle bin, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                ],
            ),
            self::pageExport(ExportFormat::Html, 'HTML'),
            self::pageExport(ExportFormat::Markdown, 'Markdown'),
            self::pageExport(ExportFormat::Pdf, 'PDF'),
            self::pageExport(ExportFormat::PlainText, 'plain text'),
            self::pageExport(ExportFormat::Zip, 'ZIP'),
            new CatalogEntry(
                new Operation('bookstack_search', 'GET', 'search'),
                'Search BookStack',
                'Search the content visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'query' => $schema->string()->description('A BookStack search query. Include filters in the query, for example guide {type:page}.')->required(),
                    'page' => $schema->integer()->min(1)->description('The result page, starting at 1.'),
                    'count' => $schema->integer()->min(1)->max(100)->description('The maximum number of results per page.'),
                ],
            ),
        ];
    }

    private static function pageExport(ExportFormat $format, string $label): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_pages_export_' . $format->value, 'GET', 'pages/{id}/export/' . $format->value, $format),
            'Export a page as ' . $label,
            'Export one BookStack page as ' . $label . ' with the rights of the signed-in account.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The page ID.')->required(),
            ],
        );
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
