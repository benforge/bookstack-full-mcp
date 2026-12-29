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
            self::READ => 'List and read pages, chapters, books, shelves, attachments, images, and comments, export pages, chapters, and books, search content, and list tags and recycle bin items, with your BookStack account.',
            self::WRITE => 'Create, update, and delete pages, chapters, books, shelves, attachments, images, and comments, move pages, chapters, and attachments, and restore and purge recycle bin items, with your BookStack account. A purge permanently deletes items and their contents. BookStack permanently deletes comments. BookStack permanently deletes images and their thumbnails. A deleted page, chapter, book, or shelf goes to the recycle bin. A deleted chapter takes its pages with it. A deleted book takes its chapters and pages with it. A deleted shelf goes alone, and its books stay available. A deleted attachment is removed permanently, with its file.',
        ];
    }
}
