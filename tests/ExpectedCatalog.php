<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests;

use BookStackFullMcp\OAuth\Scopes;

final class ExpectedCatalog
{
    public const array ENTRIES = [
        ['tool' => 'bookstack_pages_list', 'route' => 'GET pages', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_read', 'route' => 'GET pages/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_create', 'route' => 'POST pages', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_update', 'route' => 'PUT pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_pages_delete', 'route' => 'DELETE pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_pages_outline', 'route' => 'GET pages/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_read_section', 'route' => 'GET pages/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_append', 'route' => 'PUT pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_pages_replace_section', 'route' => 'PUT pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_pages_replace_text', 'route' => 'PUT pages/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_pages_export_html', 'route' => 'GET pages/{id}/export/html', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_markdown', 'route' => 'GET pages/{id}/export/markdown', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_pdf', 'route' => 'GET pages/{id}/export/pdf', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_plaintext', 'route' => 'GET pages/{id}/export/plaintext', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_pages_export_zip', 'route' => 'GET pages/{id}/export/zip', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_list', 'route' => 'GET chapters', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_read', 'route' => 'GET chapters/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_create', 'route' => 'POST chapters', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_update', 'route' => 'PUT chapters/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_chapters_delete', 'route' => 'DELETE chapters/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_chapters_export_html', 'route' => 'GET chapters/{id}/export/html', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_markdown', 'route' => 'GET chapters/{id}/export/markdown', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_pdf', 'route' => 'GET chapters/{id}/export/pdf', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_plaintext', 'route' => 'GET chapters/{id}/export/plaintext', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_chapters_export_zip', 'route' => 'GET chapters/{id}/export/zip', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_list', 'route' => 'GET books', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_read', 'route' => 'GET books/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_create', 'route' => 'POST books', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_update', 'route' => 'PUT books/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_books_delete', 'route' => 'DELETE books/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_books_export_html', 'route' => 'GET books/{id}/export/html', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_markdown', 'route' => 'GET books/{id}/export/markdown', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_pdf', 'route' => 'GET books/{id}/export/pdf', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_plaintext', 'route' => 'GET books/{id}/export/plaintext', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_books_export_zip', 'route' => 'GET books/{id}/export/zip', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_list', 'route' => 'GET shelves', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_read', 'route' => 'GET shelves/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_create', 'route' => 'POST shelves', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_shelves_update', 'route' => 'PUT shelves/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_shelves_delete', 'route' => 'DELETE shelves/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_attachments_list', 'route' => 'GET attachments', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_attachments_read', 'route' => 'GET attachments/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_attachments_create', 'route' => 'POST attachments', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_attachments_update', 'route' => 'PUT attachments/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_attachments_delete', 'route' => 'DELETE attachments/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_comments_list', 'route' => 'GET comments', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_comments_read', 'route' => 'GET comments/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_comments_create', 'route' => 'POST comments', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_comments_update', 'route' => 'PUT comments/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_comments_delete', 'route' => 'DELETE comments/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        [
            'tool' => 'bookstack_images_list',
            'route' => 'GET image-gallery',
            'scope' => Scopes::READ,
            'readOnlyHint' => true,
            'destructiveHint' => false,
        ],
        [
            'tool' => 'bookstack_images_read',
            'route' => 'GET image-gallery/{id}',
            'scope' => Scopes::READ,
            'readOnlyHint' => true,
            'destructiveHint' => false,
        ],
        [
            'tool' => 'bookstack_images_create',
            'route' => 'POST image-gallery',
            'scope' => Scopes::WRITE,
            'readOnlyHint' => false,
            'destructiveHint' => false,
        ],
        [
            'tool' => 'bookstack_images_update',
            'route' => 'PUT image-gallery/{id}',
            'scope' => Scopes::WRITE,
            'readOnlyHint' => false,
            'destructiveHint' => true,
        ],
        [
            'tool' => 'bookstack_images_delete',
            'route' => 'DELETE image-gallery/{id}',
            'scope' => Scopes::WRITE,
            'readOnlyHint' => false,
            'destructiveHint' => true,
        ],
        [
            'tool' => 'bookstack_images_read_data',
            'route' => 'GET image-gallery/{id}/data',
            'scope' => Scopes::READ,
            'readOnlyHint' => true,
            'destructiveHint' => false,
        ],
        [
            'tool' => 'bookstack_images_read_data_for_url',
            'route' => 'GET image-gallery/url/data',
            'scope' => Scopes::READ,
            'readOnlyHint' => true,
            'destructiveHint' => false,
        ],
        ['tool' => 'bookstack_revisions_list', 'route' => 'GET revisions', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_revisions_read', 'route' => 'GET revisions/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_revisions_changes', 'route' => 'GET revisions/{id}/changes', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_revisions_restore', 'route' => 'PUT revisions/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_revisions_delete', 'route' => 'DELETE revisions/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_search', 'route' => 'GET search', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_search_book', 'route' => 'GET search/book/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_search_chapter', 'route' => 'GET search/chapter/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_tags_names', 'route' => 'GET tags/names', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_tags_values_for_name', 'route' => 'GET tags/values-for-name', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_recycle_bin_list', 'route' => 'GET recycle-bin', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_recycle_bin_restore', 'route' => 'PUT recycle-bin/{deletionId}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_recycle_bin_purge', 'route' => 'DELETE recycle-bin/{deletionId}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_content_permissions_read', 'route' => 'GET content-permissions/{contentType}/{contentId}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_content_permissions_update', 'route' => 'PUT content-permissions/{contentType}/{contentId}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_content_permissions_choices_list', 'route' => 'GET content-permissions/choices', 'scope' => Scopes::WRITE, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_imports_list', 'route' => 'GET imports', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_imports_read', 'route' => 'GET imports/{id}', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_imports_create', 'route' => 'POST imports', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_imports_run', 'route' => 'POST imports/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_imports_delete', 'route' => 'DELETE imports/{id}', 'scope' => Scopes::WRITE, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_my_account_read', 'route' => 'GET my-account', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_users_list', 'route' => 'GET users', 'scope' => Scopes::ADMIN, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_users_read', 'route' => 'GET users/{id}', 'scope' => Scopes::ADMIN, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_users_create', 'route' => 'POST users', 'scope' => Scopes::ADMIN, 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_users_update', 'route' => 'PUT users/{id}', 'scope' => Scopes::ADMIN, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_users_delete', 'route' => 'DELETE users/{id}', 'scope' => Scopes::ADMIN, 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_audit_log_list', 'route' => 'GET audit-log', 'scope' => 'mcp:admin', 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_roles_list', 'route' => 'GET roles', 'scope' => 'mcp:admin', 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_roles_read', 'route' => 'GET roles/{id}', 'scope' => 'mcp:admin', 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_roles_create', 'route' => 'POST roles', 'scope' => 'mcp:admin', 'readOnlyHint' => false, 'destructiveHint' => false],
        ['tool' => 'bookstack_roles_update', 'route' => 'PUT roles/{id}', 'scope' => 'mcp:admin', 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_roles_delete', 'route' => 'DELETE roles/{id}', 'scope' => 'mcp:admin', 'readOnlyHint' => false, 'destructiveHint' => true],
        ['tool' => 'bookstack_system_read', 'route' => 'GET system', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
        ['tool' => 'bookstack_api_docs_read', 'route' => 'GET docs.json', 'scope' => Scopes::READ, 'readOnlyHint' => true, 'destructiveHint' => false],
    ];

    /**
     * The tools that read BookStack accounts and roles in the application,
     * because BookStack has no REST route for them. In catalog order.
     */
    public const array TOOLS_WITHOUT_REST_ROUTE = [
        'bookstack_content_permissions_choices_list',
        'bookstack_my_account_read',
    ];

    /** @return array<string, array{readOnlyHint: bool, destructiveHint: bool}> */
    public static function hints(): array
    {
        $hints = [];
        foreach (self::ENTRIES as $entry) {
            $hints[$entry['tool']] = [
                'readOnlyHint' => $entry['readOnlyHint'],
                'destructiveHint' => $entry['destructiveHint'],
            ];
        }

        ksort($hints);

        return $hints;
    }
}
