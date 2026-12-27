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

    public const array DESCRIPTIONS = [
        self::READ => 'List and read pages, chapters, books, shelves, and comments, export pages, chapters, and books, search content, and list tags, with your BookStack account.',
        self::WRITE => 'Create, update, and delete pages, chapters, books, shelves, and comments, and move pages and chapters, with your BookStack account. BookStack permanently deletes comments. Deleted pages, chapters, books, and shelves go to the recycle bin. A deleted chapter takes its pages with it. A deleted book takes its chapters and pages with it. A deleted shelf goes alone, and its books stay available.',
    ];
}
