<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The chapter tools exported by the BookStack API. */
final class ChapterCatalog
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
        );
    }

    private static function readEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_chapters_read', 'GET', 'chapters/{id}'),
            'Read a chapter',
            'Read one BookStack chapter and the list of its visible pages, with the rights of the signed-in account.',
            Scopes::READ,
            readOnly: true,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The chapter ID.')->required(),
            ],
        );
    }

    private static function createEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_chapters_create', 'POST', 'chapters'),
            'Create a chapter',
            'Create one BookStack chapter in a book, with the rights of the signed-in account.',
            Scopes::WRITE,
            readOnly: false,
            destructive: false,
            schema: static fn (JsonSchema $schema): array => [
                'book_id' => $schema->integer()->description('The ID of the parent book.')->required(),
                'name' => $schema->string()->max(255)->description('The chapter name.')->required(),
                ...CatalogFields::description($schema),
            ],
        );
    }

    private static function updateEntry(): CatalogEntry
    {
        return new CatalogEntry(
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
                ...CatalogFields::description($schema),
            ],
        );
    }

    private static function deleteEntry(): CatalogEntry
    {
        return new CatalogEntry(
            new Operation('bookstack_chapters_delete', 'DELETE', 'chapters/{id}'),
            'Delete a chapter',
            'Send one BookStack chapter and its pages to the recycle bin, with the rights of the signed-in account.',
            Scopes::WRITE,
            readOnly: false,
            destructive: true,
            schema: static fn (JsonSchema $schema): array => [
                'id' => $schema->integer()->description('The chapter ID.')->required(),
            ],
        );
    }
}
