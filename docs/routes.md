# BookStack REST routes and MCP tools

Use this matrix to find the MCP tools, permissions and HTTP parity tests for each route in the [pinned inventory](../tests/Fixtures/bookstack-api.json).
The [API badge](../scripts/badges.py) counts routes with a test reference in this table and checks that the tests passed.
Each row shows the input options and the successful MCP result. The path supplies the item ID where applicable.

- Every call requires BookStack API access and `mcp:read`. The scope column includes any additional consent.
  BookStack checks the account's rights on each item. Lists and searches return only visible items.
- **List** accepts `count`, `offset`, `sort` and `filter`. Prefix a sort field with `-` for descending order.
  List and search results contain `data` and `total`. **Search** accepts a query with BookStack filters, a page number from 1 and a count from 1 to 100.
- **Description** accepts plain text or HTML. HTML takes precedence. An update replaces the tags if you supply them.
- **File** means a name and padded base64 content, up to 1 MiB after decoding. The module sends the file to REST as a multipart upload.
- **Done** means that REST returns HTTP 204 and MCP returns the text `Done.`.
  Other records are structured data. Treat stored HTML and Markdown as untrusted content.
- For a PDF or ZIP, open the link in a browser with an account that can export the item.
  Draft pages have no export link. Book and chapter exports include only visible content.
- Each test reference gives the file under [tests/Http](../tests/Http) and the name in the Pest `it` call.
  A test can cover several routes or run once for each format.

## Pages

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/pages` | `bookstack_pages_list` | List | Pages | View pages | `mcp:read` | `McpProfilesTest.php: matches a filtered page list with sort, count and offset for both accounts` |
| `GET /api/pages/{id}` | `bookstack_pages_read`, `bookstack_pages_outline`, `bookstack_pages_read_section` | Page ID, optional section by block ID or title | Rendered and raw HTML, Markdown if available, active and archived comments, or outline or section HTML with revision count | View page | `mcp:read` | `McpProfilesTest.php: matches a filtered search and a page read at the same rights`<br>`PagePartTest.php: returns only headings and reads a section by block or title` |
| `POST /api/pages` | `bookstack_pages_create` | Book or chapter, name, HTML or Markdown, tags, `changelog` (1 to 180 characters) and integer `priority`. BookStack can recalculate the priority. | Published page | Create pages in parent | `mcp:read` + `mcp:write` | `PageWriteTest.php: creates a page directly in a book from HTML and a page under a chapter of a second book from Markdown, as REST does`<br>`PageAndChapterInputTest.php: records page summaries and priorities as REST does` |
| `PUT /api/pages/{id}` | `bookstack_pages_update`, `bookstack_pages_append`, `bookstack_pages_replace_section`, `bookstack_pages_replace_text` | The general update accepts a name, HTML or Markdown, tags, a parent, `changelog` (1 to 180 characters) and integer `priority`. BookStack can recalculate the priority. Partial edits use the revision count and change summary to append, replace a section or replace one match. | Page, or ID and revision count for partial edits | Update page. Moves also need delete on source and create in destination | `mcp:read` + `mcp:write` | `PageWriteTest.php: updates each page in place, then sends it to the recycle bin, with one call per page and verb, as REST does`<br>`MoveTest.php: moves a page between a book, a chapter of another book and back, and updates the links to it, as REST does`<br>`PagePartTest.php: changes only the requested part and records the change in BookStack`<br>`PageAndChapterInputTest.php: records page summaries and priorities as REST does` |
| `DELETE /api/pages/{id}` | `bookstack_pages_delete` | Page ID | Done (recycle page) | Delete page | `mcp:read` + `mcp:write` | `PageWriteTest.php: updates each page in place, then sends it to the recycle bin, with one call per page and verb, as REST does` |
| `GET /api/pages/{id}/export/html` | `bookstack_pages_export_html` | Page ID | HTML text | View page and export content | `mcp:read` | `PageExportTest.php: returns the native text export in a private tool result` |
| `GET /api/pages/{id}/export/markdown` | `bookstack_pages_export_markdown` | Page ID | Markdown text | View page and export content | `mcp:read` | `PageExportTest.php: returns the native text export in a private tool result` |
| `GET /api/pages/{id}/export/pdf` | `bookstack_pages_export_pdf` | Page ID | PDF download link | View page and export content | `mcp:read` | `PageExportTest.php: returns a link to the native export of a PDF or ZIP file, in text only`<br>`PageExportTest.php: keeps the native refusal for a page hidden from an account that can export` |
| `GET /api/pages/{id}/export/plaintext` | `bookstack_pages_export_plaintext` | Page ID | plain text | View page and export content | `mcp:read` | `PageExportTest.php: returns the native text export in a private tool result` |
| `GET /api/pages/{id}/export/zip` | `bookstack_pages_export_zip` | Page ID | ZIP download link | View page and export content | `mcp:read` | `PageExportTest.php: returns a link to the native export of a PDF or ZIP file, in text only`<br>`PageExportTest.php: keeps the native refusal for a page hidden from an account that can export` |

## Chapters

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/chapters` | `bookstack_chapters_list` | List | Chapters | View chapters | `mcp:read` | `ChapterTest.php: lists and reads chapters as REST does, with an empty list and without the hidden chapter` |
| `GET /api/chapters/{id}` | `bookstack_chapters_read` | Chapter ID | Chapter and visible pages | View chapter | `mcp:read` | `ChapterTest.php: lists and reads chapters as REST does, with an empty list and without the hidden chapter` |
| `POST /api/chapters` | `bookstack_chapters_create` | Book, name, description, tags, `default_template_id` (integer or null) and integer `priority`. BookStack can recalculate the priority. | Chapter | Create chapters in book | `mcp:read` + `mcp:write` | `ChapterTest.php: creates a chapter with tags from HTML and from plain text, then updates its fields and tags, as REST does`<br>`PageAndChapterInputTest.php: sets, keeps and clears the chapter template and sets priority as REST does` |
| `PUT /api/chapters/{id}` | `bookstack_chapters_update` | Name, description, tags, destination book, `default_template_id` (visible template ID to set, null to clear, omit to keep) and integer `priority`. BookStack can recalculate the priority. | Chapter | Update chapter. Moves also need delete on source and create in destination | `mcp:read` + `mcp:write` | `ChapterTest.php: creates a chapter with tags from HTML and from plain text, then updates its fields and tags, as REST does`<br>`MoveTest.php: moves a chapter with its pages to another book and back, and updates the links to them, as REST does`<br>`PageAndChapterInputTest.php: sets, keeps and clears the chapter template and sets priority as REST does` |
| `DELETE /api/chapters/{id}` | `bookstack_chapters_delete` | Chapter ID | Done (recycle chapter and pages) | Delete chapter | `mcp:read` + `mcp:write` | `ChapterTest.php: sends a chapter and its pages to the recycle bin, with one deletion, as REST does` |
| `GET /api/chapters/{id}/export/html` | `bookstack_chapters_export_html` | Chapter ID | HTML text | View chapter and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/chapters/{id}/export/markdown` | `bookstack_chapters_export_markdown` | Chapter ID | Markdown text | View chapter and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/chapters/{id}/export/pdf` | `bookstack_chapters_export_pdf` | Chapter ID | PDF download link | View chapter and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/chapters/{id}/export/plaintext` | `bookstack_chapters_export_plaintext` | Chapter ID | plain text | View chapter and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/chapters/{id}/export/zip` | `bookstack_chapters_export_zip` | Chapter ID | ZIP download link | View chapter and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |

## Books

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/books` | `bookstack_books_list` | List | Books | View books | `mcp:read` | `OrganizationTest.php: lists and reads existing books and shelves as REST does` |
| `GET /api/books/{id}` | `bookstack_books_read` | Book ID | Book and visible chapters and pages | View book | `mcp:read` | `OrganizationTest.php: lists and reads existing books and shelves as REST does` |
| `POST /api/books` | `bookstack_books_create` | Name, description, tags, cover file, default template | Book | Create book | `mcp:read` + `mcp:write` | `OrganizationTest.php: creates and updates tags as REST does`<br>`CoverImageTest.php: creates, replaces and removes the cover of a book and a shelf with the same stored bytes as REST` |
| `PUT /api/books/{id}` | `bookstack_books_update` | Name, description, tags, cover file or default template (null clears either) | Book | Update book | `mcp:read` + `mcp:write` | `OrganizationTest.php: creates and updates tags as REST does`<br>`CoverImageTest.php: creates, replaces and removes the cover of a book and a shelf with the same stored bytes as REST` |
| `DELETE /api/books/{id}` | `bookstack_books_delete` | Book ID | Done (recycle book and contents) | Delete book | `mcp:read` + `mcp:write` | `OrganizationTest.php: deletes books with their chapters and pages and keeps the remaining shelf books as REST does` |
| `GET /api/books/{id}/export/html` | `bookstack_books_export_html` | Book ID | HTML text | View book and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/books/{id}/export/markdown` | `bookstack_books_export_markdown` | Book ID | Markdown text | View book and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/books/{id}/export/pdf` | `bookstack_books_export_pdf` | Book ID | PDF download link | View book and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/books/{id}/export/plaintext` | `bookstack_books_export_plaintext` | Book ID | plain text | View book and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |
| `GET /api/books/{id}/export/zip` | `bookstack_books_export_zip` | Book ID | ZIP download link | View book and export content | `mcp:read` | `ContentExportTest.php: returns the native chapter or book export in a private tool result` |

## Shelves

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/shelves` | `bookstack_shelves_list` | List | Shelves | View shelves | `mcp:read` | `OrganizationTest.php: lists and reads existing books and shelves as REST does` |
| `GET /api/shelves/{id}` | `bookstack_shelves_read` | Shelf ID | Shelf and visible books | View shelf | `mcp:read` | `OrganizationTest.php: lists and reads existing books and shelves as REST does` |
| `POST /api/shelves` | `bookstack_shelves_create` | Name, description, tags, cover file, ordered book IDs | Shelf | Create shelf | `mcp:read` + `mcp:write` | `OrganizationTest.php: creates and updates tags as REST does`<br>`CoverImageTest.php: creates, replaces and removes the cover of a book and a shelf with the same stored bytes as REST` |
| `PUT /api/shelves/{id}` | `bookstack_shelves_update` | Name, description, tags, cover file (null to remove), ordered book IDs (replace visible links) | Shelf | Update shelf | `mcp:read` + `mcp:write` | `OrganizationTest.php: creates and updates tags as REST does`<br>`CoverImageTest.php: creates, replaces and removes the cover of a book and a shelf with the same stored bytes as REST` |
| `DELETE /api/shelves/{id}` | `bookstack_shelves_delete` | Shelf ID | Done (recycle shelf only) | Delete shelf | `mcp:read` + `mcp:write` | `OrganizationTest.php: changes ordered shelf links like REST and keeps books when the shelf is deleted` |

## Attachments

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/attachments` | `bookstack_attachments_list` | List | Attachments | View page | `mcp:read` | `AttachmentTest.php: creates, reads, lists, updates and deletes a link attachment as REST does` |
| `GET /api/attachments/{id}` | `bookstack_attachments_read` | Attachment ID | Details, links and URL or base64 file (up to 1 MiB) | View page | `mcp:read` | `AttachmentTest.php: creates, reads, lists, updates and deletes a link attachment as REST does`<br>`AttachmentTest.php: uploads, reads, replaces and deletes a file attachment with the same bytes as REST` |
| `POST /api/attachments` | `bookstack_attachments_create` | Page, name and file or link | Attachment | Create attachments and update page | `mcp:read` + `mcp:write` | `AttachmentTest.php: creates, reads, lists, updates and deletes a link attachment as REST does`<br>`AttachmentTest.php: uploads, reads, replaces and deletes a file attachment with the same bytes as REST` |
| `PUT /api/attachments/{id}` | `bookstack_attachments_update` | Name, file, link or destination page | Attachment | Update attachment and page, including destination on move | `mcp:read` + `mcp:write` | `AttachmentTest.php: creates, reads, lists, updates and deletes a link attachment as REST does`<br>`AttachmentTest.php: uploads, reads, replaces and deletes a file attachment with the same bytes as REST`<br>`AttachmentTest.php: moves an attachment to another page only with the rights on both pages, as REST does` |
| `DELETE /api/attachments/{id}` | `bookstack_attachments_delete` | Attachment ID | Done (permanent) | Delete attachment and update page | `mcp:read` + `mcp:write` | `AttachmentTest.php: creates, reads, lists, updates and deletes a link attachment as REST does`<br>`AttachmentTest.php: uploads, reads, replaces and deletes a file attachment with the same bytes as REST` |

## Comments

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/comments` | `bookstack_comments_list` | List | Comments | View page | `mcp:read` | `CommentTest.php: lists only comments on visible pages and refuses a hidden comment as REST does` |
| `GET /api/comments/{id}` | `bookstack_comments_read` | Global comment ID | Comment with direct replies | View page | `mcp:read` | `CommentTest.php: creates comments and replies by local number and reads the thread as REST does` |
| `POST /api/comments` | `bookstack_comments_create` | Page, HTML, optional selection reference or local reply target | Comment or reply | View page and create comments | `mcp:read` + `mcp:write` | `CommentTest.php: creates comments and replies by local number and reads the thread as REST does` |
| `PUT /api/comments/{id}` | `bookstack_comments_update` | HTML for any comment or archive flag for a top-level thread | Updated comment | View page and update comment | `mcp:read` + `mcp:write` | `CommentTest.php: edits, archives, restores and permanently deletes a comment as REST does` |
| `DELETE /api/comments/{id}` | `bookstack_comments_delete` | Global comment ID | Done (permanent) | View page and delete comment | `mcp:read` + `mcp:write` | `CommentTest.php: edits, archives, restores and permanently deletes a comment as REST does` |

## Images

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/image-gallery` | `bookstack_images_list` | List | Gallery images and drawings | View associated content | `mcp:read` | `ImageGalleryTest.php: matches the REST image cycle and replaces the file without changing the image ID` |
| `GET /api/image-gallery/{id}` | `bookstack_images_read` | Image ID | Details, URLs and markup | View associated content | `mcp:read` | `ImageGalleryTest.php: matches the REST image cycle and replaces the file without changing the image ID` |
| `POST /api/image-gallery` | `bookstack_images_create` | Page, gallery or drawio, image file, optional name | Image details | Create images and update page | `mcp:read` + `mcp:write` | `ImageGalleryTest.php: matches the REST image cycle and replaces the file without changing the image ID` |
| `PUT /api/image-gallery/{id}` | `bookstack_images_update` | Name or replacement file with same extension, or both | Image details | Update image and page | `mcp:read` + `mcp:write` | `ImageGalleryTest.php: matches the REST image cycle and replaces the file without changing the image ID` |
| `DELETE /api/image-gallery/{id}` | `bookstack_images_delete` | Image ID | Done (includes thumbnails) | Delete image and update page | `mcp:read` + `mcp:write` | `ImageGalleryTest.php: matches the REST image cycle and replaces the file without changing the image ID` |
| `GET /api/image-gallery/{id}/data` | `bookstack_images_read_data` | Image ID | Image content with media type (up to 1 MiB) | View associated content | `mcp:read` | `ImageGalleryTest.php: reads the native image by ID and URL with read consent` |
| `GET /api/image-gallery/url/data` | `bookstack_images_read_data_for_url` | BookStack URL for image, drawing, cover, avatar or logo | Image content with media type (up to 1 MiB) | View associated content where applicable | `mcp:read` | `ImageGalleryTest.php: reads the native image by ID and URL with read consent`<br>`ImageGalleryTest.php: reads a visible cover by URL like REST`<br>`ImageGalleryTest.php: reads an avatar or site logo by URL like REST` |

## Page revisions

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/revisions` | `bookstack_revisions_list` | List | Page revisions | View revisions and page | `mcp:read` | `RevisionTest.php: lists, reads, compares, restores and deletes page revisions as REST does` |
| `GET /api/revisions/{id}` | `bookstack_revisions_read` | Revision ID | Preview HTML, raw HTML and Markdown if present | View revisions and page | `mcp:read` | `RevisionTest.php: lists, reads, compares, restores and deletes page revisions as REST does` |
| `GET /api/revisions/{id}/changes` | `bookstack_revisions_changes` | Revision ID | HTML diff and previous revision ID or null | View revisions and page | `mcp:read` | `RevisionTest.php: lists, reads, compares, restores and deletes page revisions as REST does` |
| `PUT /api/revisions/{id}` | `bookstack_revisions_restore` | Revision ID | Done (restore name and body, add revision) | View revisions and page and update page | `mcp:read` + `mcp:write` | `RevisionTest.php: lists, reads, compares, restores and deletes page revisions as REST does` |
| `DELETE /api/revisions/{id}` | `bookstack_revisions_delete` | Non-current revision ID | Done (permanent) | View revisions and page and delete page | `mcp:read` + `mcp:write` | `RevisionTest.php: lists, reads, compares, restores and deletes page revisions as REST does` |

## Search and tags

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/search` | `bookstack_search` | Search | Matching shelves, books, chapters and pages | View content | `mcp:read` | `McpProfilesTest.php: matches a filtered search and a page read at the same rights` |
| `GET /api/search/book/{id}` | `bookstack_search_book` | Book ID and search | Matching chapters and pages | View book and matching items | `mcp:read` | `SearchAndTagsTest.php: keeps paged search results inside the requested book or chapter` |
| `GET /api/search/chapter/{id}` | `bookstack_search_chapter` | Chapter ID and search | Matching pages | View chapter and matching pages | `mcp:read` | `SearchAndTagsTest.php: keeps paged search results inside the requested book or chapter` |
| `GET /api/tags/names` | `bookstack_tags_names` | List with name filter | Distinct names and usage counts | View tagged content | `mcp:read` | `SearchAndTagsTest.php: lists distinct visible tag names and counts with the native name filter and offset` |
| `GET /api/tags/values-for-name` | `bookstack_tags_values_for_name` | Tag name and list with value filter | Distinct values and usage counts | View tagged content | `mcp:read` | `SearchAndTagsTest.php: lists distinct values for one visible tag name and applies the native value filter` |

## Recycle bin

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/recycle-bin` | `bookstack_recycle_bin_list` | List | Top-level deletions | Manage app settings and all content permissions | `mcp:read` | `RecycleBinTest.php: lists the same recycle bin entries as REST with read consent` |
| `PUT /api/recycle-bin/{deletionId}` | `bookstack_recycle_bin_restore` | Deletion ID | `restore_count` (zero if parent still deleted) | Manage app settings and all content permissions | `mcp:read` + `mcp:write` | `RecycleBinTest.php: changes one recycle bin entry and its contents as REST does` |
| `DELETE /api/recycle-bin/{deletionId}` | `bookstack_recycle_bin_purge` | Deletion ID | `delete_count` (permanent purge) | Manage app settings and all content permissions | `mcp:read` + `mcp:write` | `RecycleBinTest.php: changes one recycle bin entry and its contents as REST does` |

## Content permissions

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/content-permissions/{contentType}/{contentId}` | `bookstack_content_permissions_read` | Bookshelf, book, chapter or page and ID | Owner, role overrides and fallback settings | Manage permissions on item | `mcp:read` | `ContentPermissionTest.php: reads the same owner and permission overrides as REST with read consent` |
| `PUT /api/content-permissions/{contentType}/{contentId}` | `bookstack_content_permissions_update` | Same item types and ID, owner, role overrides (empty to clear), fallback rights or inheritance | Updated owner and permission settings | Manage permissions on item | `mcp:read` + `mcp:write` | `ContentPermissionTest.php: changes the owner, role and fallback permissions and clears overrides as REST does` |

## ZIP imports

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/imports` | `bookstack_imports_list` | List | Pending imports | Import content (own imports or manage app settings for others) | `mcp:read` | `ImportTest.php: lists pending imports for each owner and for the settings manager as REST does` |
| `GET /api/imports/{id}` | `bookstack_imports_read` | Import ID | Pending import with content details | Import content (own imports or manage app settings for others) | `mcp:read` | `ImportTest.php: uploads, lists, reads and runs book, chapter and page imports as REST does, and the content is readable` |
| `POST /api/imports` | `bookstack_imports_create` | Portable book, chapter or page ZIP file | Pending import | Import content | `mcp:read` + `mcp:write` | `ImportTest.php: uploads, lists, reads and runs book, chapter and page imports as REST does, and the content is readable` |
| `POST /api/imports/{id}` | `bookstack_imports_run` | Import ID. For a chapter add a book parent. For a page add a book or chapter parent | Created item, pending import removed | Import content (own imports or manage app settings for others) and create each included content type in its destination | `mcp:read` + `mcp:write` | `ImportTest.php: uploads, lists, reads and runs book, chapter and page imports as REST does, and the content is readable` |
| `DELETE /api/imports/{id}` | `bookstack_imports_delete` | Import ID | Done (remove pending import and ZIP) | Import content (own imports or manage app settings for others) | `mcp:read` + `mcp:write` | `ImportTest.php: deletes a pending import as REST does` |

## Accounts and audit log

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/users` | `bookstack_users_list` | List | Accounts with email, external ID, activity and avatar | Manage users | `mcp:read` + `mcp:admin` | `UserTest.php: lists, creates, reads, updates and deletes an account as REST does for the same account` |
| `GET /api/users/{id}` | `bookstack_users_read` | Account ID | Account with roles | Manage users | `mcp:read` + `mcp:admin` | `UserTest.php: lists, creates, reads, updates and deletes an account as REST does for the same account` |
| `POST /api/users` | `bookstack_users_create` | Name, email, password or invitation, external ID, language, roles | Account without password | Manage users | `mcp:read` + `mcp:admin` | `UserTest.php: lists, creates, reads, updates and deletes an account as REST does for the same account` |
| `PUT /api/users/{id}` | `bookstack_users_update` | Name, email, password, external ID, language or roles | Updated account without password | Manage users | `mcp:read` + `mcp:admin` | `UserTest.php: lists, creates, reads, updates and deletes an account as REST does for the same account` |
| `DELETE /api/users/{id}` | `bookstack_users_delete` | Account ID, optional ownership transfer target | Done (permanent) | Manage users | `mcp:read` + `mcp:admin` | `UserTest.php: lists, creates, reads, updates and deletes an account as REST does for the same account` |
| `GET /api/audit-log` | `bookstack_audit_log_list` | List | Events with user details and IP addresses | Manage app settings and manage users | `mcp:read` + `mcp:admin` | `AuditLogTest.php: reads the same audit events as REST without changing the log` |

## Roles

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/roles` | `bookstack_roles_list` | List | Roles with user and permission counts | Manage roles | `mcp:read` + `mcp:admin` | `RoleTest.php: lists and reads the same roles and members as REST` |
| `GET /api/roles/{id}` | `bookstack_roles_read` | Role ID | Role with permissions and members | Manage roles | `mcp:read` + `mcp:admin` | `RoleTest.php: lists and reads the same roles and members as REST` |
| `POST /api/roles` | `bookstack_roles_create` | Display name, description, MFA flag, external ID and permission names | Role with permissions and members | Manage roles | `mcp:read` + `mcp:admin` | `RoleTest.php: creates, replaces and clears role permissions and deletes the role like REST` |
| `PUT /api/roles/{id}` | `bookstack_roles_update` | Role fields or replacement permissions (empty to clear) | Updated role with permissions and members | Manage roles | `mcp:read` + `mcp:admin` | `RoleTest.php: creates, replaces and clears role permissions and deletes the role like REST` |
| `DELETE /api/roles/{id}` | `bookstack_roles_delete` | Unprotected role ID | Done (remove role, memberships and content permissions) | Manage roles | `mcp:read` + `mcp:admin` | `RoleTest.php: creates, replaces and clears role permissions and deletes the role like REST` |

## Instance and API

| REST route | MCP tools | Input | Result | BookStack permission | MCP scopes | HTTP parity test |
| --- | --- | --- | --- | --- | --- | --- |
| `GET /api/system` | `bookstack_system_read` | None | Version, instance ID, app name, logo and base URL | API access | `mcp:read` | `SystemTest.php: reads the same instance details as REST without changing BookStack` |
| `GET /api/docs.json` | `bookstack_api_docs_read` | None | Complete API documentation | API access | `mcp:read` | `SystemTest.php: reads the same complete API documentation as REST without changing BookStack` |

## Tools without a REST route

BookStack has no REST route for these reads. The module reads the BookStack accounts and roles as the signed-in account.
Each item gives its ID and name only.

| MCP tool | Input | Result | BookStack permission | MCP scopes | HTTP test |
| --- | --- | --- | --- | --- | --- |
| `bookstack_content_permissions_choices_list` | Optional search text for account names | Roles except Admin by display name, and at most 20 accounts by name | Manage users, or manage permissions on own or all items; never the guest account | `mcp:read` + `mcp:write` | `ContentPermissionChoicesTest.php: lists the roles except Admin and the first 20 accounts by name, with one right to choose them` |
| `bookstack_my_account_read` | None | ID and name of the signed-in account | API access | `mcp:read` | `MyAccountTest.php: reads exactly the ID and name of the signed-in account with read consent` |
