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

    public const string ADMIN = 'mcp:admin';

    /**
     * The scopes that discovery offers before a client asks for more access.
     *
     * @return list<self::READ|self::WRITE>
     */
    public static function initial(): array
    {
        return [self::READ, self::WRITE];
    }

    /**
     * The consent page description of each scope, by scope name.
     *
     * @return array<self::READ|self::WRITE|self::ADMIN, non-empty-string>
     */
    public static function descriptions(): array
    {
        return [
            self::READ => 'List and read pages, chapters, books, shelves, attachments, images, comments, revisions, and imports, compare revisions, export pages, chapters, and books, search content, list tags and recycle bin items, and read content permissions, system details, API documentation, and your account name, with your BookStack account. A revision is a saved version of a page, with its content as BookStack stores it.',
            self::WRITE => 'Create, update, and delete pages, chapters, books, shelves, attachments, images, and comments, restore and delete revisions, upload, run, and delete imports, move pages, chapters, and attachments, restore and purge recycle bin items, list roles and accounts to choose, and update content permissions, with your BookStack account. An import is a portable ZIP export of a book, chapter, or page. Running an import adds its content to BookStack and removes the import. BookStack permanently deletes imports and their ZIP files. A restored revision replaces the name and content of its page, and BookStack adds a new revision to the page history. BookStack permanently deletes revisions. Depending on the BookStack permissions of your account, the client can list the names of the accounts and roles to choose, and change the owner and the permissions of an item. The client can change the owner and remove access to a book and its contents. A purge permanently deletes items and their contents. BookStack permanently deletes comments. BookStack permanently deletes images and their thumbnails. A deleted page, chapter, book, or shelf goes to the recycle bin. A deleted chapter takes its pages with it. A deleted book takes its chapters and pages with it. A deleted shelf goes alone, and its books stay available. A deleted attachment is removed permanently, with its file.',
            self::ADMIN => 'List audit log entries, accounts, and roles, and read, create, update, and delete accounts and roles. Audit log entries can include IP addresses. Depending on the BookStack permissions of your account and the operation, the client can see the email addresses of accounts, and the permissions and members of roles. BookStack permanently deletes accounts. BookStack permanently deletes roles and removes them from all members. This access can change the permissions of roles and accounts, including your own account. It can give the Admin role to any account, including your own. Your account can lose its own right to manage accounts and roles. Changes take effect immediately.',
        ];
    }
}
