<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * The OAuth scopes of the MCP server. The consent page shows the description
 * of each scope that the client asks for.
 */
final class Scopes
{
    public const string READ = 'mcp:read';

    public const string WRITE = 'mcp:write';

    /**
     * The consent page description of each scope, by scope name.
     *
     * @return array<self::READ|self::WRITE, non-empty-string>
     */
    public static function descriptions(): array
    {
        return [
            self::READ => 'List and read pages, chapters, books, shelves, attachments, images, comments, and revisions, compare revisions, export pages, chapters, and books, search content, list tags and recycle bin items, and read content permissions, with your BookStack account. A revision is a saved version of a page, with its content as BookStack stores it.',
            self::WRITE => 'Create, update, and delete pages, chapters, books, shelves, attachments, images, and comments, restore and delete revisions, move pages, chapters, and attachments, restore and purge recycle bin items, and update content permissions, with your BookStack account. A restored revision replaces the name and content of its page, and BookStack adds a new revision to the page history. BookStack permanently deletes revisions. The client can change the owner and remove access to a book and its contents. A purge permanently deletes items and their contents. BookStack permanently deletes comments. BookStack permanently deletes images and their thumbnails. A deleted page, chapter, book, or shelf goes to the recycle bin. A deleted chapter takes its pages with it. A deleted book takes its chapters and pages with it. A deleted shelf goes alone, and its books stay available. A deleted attachment is removed permanently, with its file.',
        ];
    }
}
