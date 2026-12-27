<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The page tools exported by the BookStack API. */
final class PageCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('pages', 'page');

        return [
            $tools->listing('pages', '{"book_id": 1, "name:like": "%guide%"}'),
            $tools->read('Read one BookStack page with the rights of the signed-in account.'),
            $tools->create('Create one BookStack page in a book or a chapter, with the rights of the signed-in account.', self::createFields(...)),
            $tools->update('Update the name or the content of one BookStack page, or move it to another book or chapter, with the rights of the signed-in account. The page keeps its ID.', self::updateFields(...)),
            $tools->delete('Send one BookStack page to the recycle bin, with the rights of the signed-in account.'),
        ];
    }

    /** @return array<string, Type> */
    private static function createFields(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->description('The ID of the parent book. Give this or chapter_id.'),
            'chapter_id' => $schema->integer()->description('The ID of the parent chapter. Give this or book_id.'),
            'name' => $schema->string()->max(255)->description('The page name.')->required(),
            'html' => $schema->string()->description('The page content as HTML. Give this or markdown.'),
            'markdown' => $schema->string()->description('The page content as Markdown. Give this or html.'),
            'tags' => CatalogFields::tags($schema),
        ];
    }

    /** @return array<string, Type> */
    private static function updateFields(JsonSchema $schema): array
    {
        return [
            'book_id' => $schema->integer()->description('The ID of a new parent book. The page moves to the top level of this book.'),
            'chapter_id' => $schema->integer()->description('The ID of a new parent chapter. The page moves into this chapter. This argument wins over book_id.'),
            'name' => $schema->string()->min(1)->max(255)->description('The new page name.'),
            'html' => $schema->string()->description('The new page content as HTML.'),
            'markdown' => $schema->string()->description('The new page content as Markdown.'),
            'tags' => CatalogFields::tags($schema),
        ];
    }
}
