<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\ExportFormat;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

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
                'Update the name or the content of one BookStack page, or move it to another book or chapter, with the rights of the signed-in account. The page keeps its ID.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The page ID.')->required(),
                    'book_id' => $schema->integer()->description('The ID of a new parent book. The page moves to the top level of this book.'),
                    'chapter_id' => $schema->integer()->description('The ID of a new parent chapter. The page moves into this chapter. This argument wins over book_id.'),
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
                new Operation('bookstack_chapters_list', 'GET', 'chapters'),
                'List chapters',
                'List BookStack chapters visible to the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'count' => $schema->integer()->description('The maximum number of chapters to return.'),
                    'offset' => $schema->integer()->description('The number of chapters to skip.'),
                    'sort' => $schema->string()->description('A BookStack field. Use a minus sign before it for descending order.'),
                    'filter' => $schema->object()->description('BookStack filters, for example {"book_id": 1, "name:like": "%guide%"}. Omit this argument for no filter.'),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_read', 'GET', 'chapters/{id}'),
                'Read a chapter',
                'Read one BookStack chapter and the list of its visible pages, with the rights of the signed-in account.',
                Scopes::READ,
                readOnly: true,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The chapter ID.')->required(),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_create', 'POST', 'chapters'),
                'Create a chapter',
                'Create one BookStack chapter in a book, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: false,
                schema: static fn (JsonSchema $schema): array => [
                    'book_id' => $schema->integer()->description('The ID of the parent book.')->required(),
                    'name' => $schema->string()->max(255)->description('The chapter name.')->required(),
                    ...self::chapterFields($schema),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_update', 'PUT', 'chapters/{id}'),
                'Update a chapter',
                'Update the fields or the tags of one BookStack chapter, or move it with its pages to another book, with the rights of the signed-in account. The chapter keeps its ID.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The chapter ID.')->required(),
                    'book_id' => $schema->integer()->description('The ID of a new parent book. The chapter moves to this book with its pages.'),
                    'name' => $schema->string()->min(1)->max(255)->description('The new chapter name.'),
                    ...self::chapterFields($schema),
                ],
            ),
            new CatalogEntry(
                new Operation('bookstack_chapters_delete', 'DELETE', 'chapters/{id}'),
                'Delete a chapter',
                'Send one BookStack chapter and its pages to the recycle bin, with the rights of the signed-in account.',
                Scopes::WRITE,
                readOnly: false,
                destructive: true,
                schema: static fn (JsonSchema $schema): array => [
                    'id' => $schema->integer()->description('The chapter ID.')->required(),
                ],
            ),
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

    /**
     * The optional chapter fields of the native create and update routes.
     *
     * @return array<string, Type>
     */
    private static function chapterFields(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->max(1900)->description('The chapter description as plain text. Give this or description_html.'),
            'description_html' => $schema->string()->max(2000)->description('The chapter description as HTML. This argument wins over description.'),
            'tags' => $schema->array()->items($schema->object([
                'name' => $schema->string()->description('The tag name.')->required(),
                'value' => $schema->string()->description('The tag value.'),
            ])->withoutAdditionalProperties())->description('The tags of the chapter. On an update, this list replaces all tags. Omit this argument to keep the tags.'),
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
