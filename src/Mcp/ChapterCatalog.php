<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The chapter tools exported by the BookStack API. */
final class ChapterCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('chapters', 'chapter');

        return [
            $tools->listing('chapters', '{"book_id": 1, "name:like": "%guide%"}'),
            $tools->read('Read one BookStack chapter and the list of its visible pages, with the rights of the signed-in account.'),
            $tools->create('Create one BookStack chapter in a book, with the rights of the signed-in account.', self::createFields(...)),
            $tools->update('Update the fields or the tags of one BookStack chapter, or move it with its pages to another book, with the rights of the signed-in account. The chapter keeps its ID.', self::updateFields(...)),
            $tools->delete('Send one BookStack chapter and its pages to the recycle bin, with the rights of the signed-in account.'),
        ];
    }

    /** @return array<string, Type> */
    private static function createFields(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->description('The ID of the parent book.')->required(),
            'name' => $schema->string()->max(255)->description('The chapter name.')->required(),
            ...self::chapterFields($schema),
        ];
    }

    /** @return array<string, Type> */
    private static function updateFields(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->description('The ID of a new parent book. The chapter moves to this book with its pages.'),
            'name' => $schema->string()->min(1)->max(255)->description('The new chapter name.'),
            ...self::chapterFields($schema),
        ];
    }

    /** @return array<string, Type> */
    private static function chapterFields(JsonSchema $schema): array
    {
        return [
            ...CatalogFields::description($schema),
            'default_template_id' => $schema->integer()->nullable()
                ->description('The ID of a visible page template for the chapter. On update, give null to clear it or omit it to keep it.'),
            'priority' => CatalogFields::priority($schema),
        ];
    }
}
