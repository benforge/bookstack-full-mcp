<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The page tools exported by the BookStack API. */
final class PageCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        return [
            self::listEntries(),
            self::readEntry(),
            self::createEntry(),
            self::updateEntry(),
            self::deleteEntry(),
        ];
    }

    private static function listEntries(): CatalogEntry
    {
        return new CatalogEntry(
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
        );
    }

    private static function readEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_pages_read', 'GET', 'pages/{id}'),
            'Read a page',
            'Read one BookStack page with the rights of the signed-in account.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The page ID.')->required(),
            ],
        );
    }

    private static function createEntry(): CatalogEntry
    {
        return new CatalogEntry(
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
                'tags' => CatalogFields::tags($schema),
            ],
        );
    }

    private static function updateEntry(): CatalogEntry
    {
        return new CatalogEntry(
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
                'tags' => CatalogFields::tags($schema),
            ],
        );
    }

    private static function deleteEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_pages_delete', 'DELETE', 'pages/{id}'),
            'Delete a page',
            'Send one BookStack page to the recycle bin, with the rights of the signed-in account.',
            Scopes::WRITE,
            readOnly: false,
            destructive: true,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The page ID.')->required(),
            ],
        );
    }
}
