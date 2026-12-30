<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\Tools\PageAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The page tools exported by the BookStack API. */
final class PageCatalog
{
    /** @return list<CatalogEntry> */
    public static function entries(): array
    {
        $tools = new CrudCatalog('pages', 'page');
        $selection = ' After an edit, read the outline again before you select a section by block ID.';

        return [
            $tools->listing('pages', '{"book_id": 1, "name:like": "%guide%"}'),
            $tools->read('Read one BookStack page with the rights of the signed-in account.'),
            $tools->create('Create one BookStack page in a book or a chapter, with the rights of the signed-in account.', self::createFields(...)),
            $tools->update('Update the fields or the content of one BookStack page, or move it to another book or chapter, with the rights of the signed-in account. The page keeps its ID.', self::updateFields(...)),
            $tools->delete('Send one BookStack page to the recycle bin, with the rights of the signed-in account.'),
            $tools->pagePart(PageAction::Outline, 'Read a page outline', 'List headings at levels 1 to 6 that are not nested in another block on a published page. Return each heading with its block ID and level, and the page revision_count without the page body.', static fn (): array => []),
            $tools->pagePart(PageAction::ReadSection, 'Read a page section', 'Read only the section body and its subsections in stored HTML, with revision_count.' . $selection, self::section(...)),
            $tools->pagePart(PageAction::Append, 'Update a page by appending text', 'Append a paragraph to one published page. Refuse text that contains page includes such as {{@42}}. Refuse a link definition that changes how the existing Markdown appears. On a Markdown page, a list item that follows a list can make the whole list loose: BookStack can then show the list with more space between its items.', self::edit(...)),
            $tools->pagePart(PageAction::ReplaceSection, 'Update a page section', 'Replace the body of a section including subsections. Keep the heading. Refuse changes to includes.' . $selection, static fn (JsonSchema $schema): array => [...self::edit($schema), ...self::section($schema)]),
            $tools->pagePart(PageAction::ReplaceText, 'Update text on a page', 'Replace exactly one case-sensitive match. Refuse changes to includes.', static fn (JsonSchema $schema): array => [
                ...self::edit($schema),
                'find' => $schema->string()->min(1)->description('Exact Markdown source or text in one HTML text node.')->required(),
            ]),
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
            'changelog' => self::changelog($schema),
            'priority' => CatalogFields::priority($schema),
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
            'changelog' => self::changelog($schema),
            'priority' => CatalogFields::priority($schema),
        ];
    }

    private static function changelog(JsonSchema $schema): Type
    {
        return $schema->string()->min(1)->max(180)->description('A summary for the page history.');
    }

    /** @return array<string, Type> */
    private static function section(JsonSchema $schema): array
    {
        return ['section' => $schema->string()->min(1)->description('A heading block ID or exact unique title from the outline.')->required()];
    }

    /** @return array<string, Type> */
    private static function edit(JsonSchema $schema): array
    {
        return [
            'revision_count' => $schema->integer()->description('Use the revision_count from the last read or outline. Read again on conflict.')->required(),
            'changelog' => self::changelog($schema)->required(),
            'content' => $schema->string()->min(1)->description('The new text. Use Markdown if the page has Markdown source or is empty with the Markdown editor. Otherwise, use plain text, even for HTML-only pages with the Markdown editor.')->required(),
        ];
    }
}
