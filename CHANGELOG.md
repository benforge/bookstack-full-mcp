# Changelog

## v1.0.1

### Sign-in and permissions

- On the consent page, the read access includes reading your account name, and the write access includes listing the roles and accounts to choose. See [Sign in](docs/guide/connect.md#sign-in).

### Tool families

- Let the BookStack administrator turn off the tool that reads your account name and the tool that lists the roles and accounts to choose. See [Turn off tool families](docs/guide/install.md#turn-off-tool-families).

### Content

- Add a tool that reads the name of the signed-in account, for example to find your own comments and replies. See [Discuss a page in comments](docs/guide/use.md#discuss-a-page-in-comments).
- Add a tool that reads the names of roles and accounts, to help you choose the owner or the roles when you change the permissions of a shelf, book, chapter, or page. See [Read and change content permissions](docs/guide/use.md#read-and-change-content-permissions).

### Documentation

- Add the tools that have no BookStack REST route to the [route matrix](https://github.com/benforge/bookstack-full-mcp/blob/main/docs/routes.md#tools-without-a-rest-route).

### Install and tests

- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.

## v1.0.0

### Sign-in and permissions

- On the consent page, the read access names the details of the BookStack instance and the BookStack API documentation. See [Sign in](docs/guide/connect.md#sign-in).
- On the consent page, the administrative access describes what the client can see of accounts and roles with the BookStack permissions of the account. See [Sign in](docs/guide/connect.md#sign-in).

### Instance details and API documentation

- Add tools to read the details of the BookStack instance, such as its version, and the API documentation that BookStack publishes. See [Read the instance details and the API documentation](docs/guide/use.md#read-the-instance-details-and-the-api-documentation).

### Tool families

- Let the BookStack administrator turn off the families of tools that the users do not need. See [Turn off tool families](docs/guide/install.md#turn-off-tool-families).

### Audit log, accounts, and roles

- Name the read access, the administrative access, and the BookStack permissions of the operation in the description of each tool for the audit log, accounts, and roles. The client reads this description. See [Read the audit log](docs/guide/use.md#read-the-audit-log), [Manage accounts](docs/guide/use.md#manage-accounts), and [Manage roles](docs/guide/use.md#manage-roles).

### Content

- Give a change summary and a sort priority when you create or update a page. See [Create and modify](docs/guide/use.md#create-and-modify).
- Set the default page template of a chapter and request its sort priority when you create or update it. An update can also remove the template. See [Create and modify](docs/guide/use.md#create-and-modify).
- When BookStack refuses a call with errors for specific fields, the tool error lists these errors. See [Troubleshoot](docs/guide/troubleshoot.md).

### Documentation

- Add the [route matrix](https://github.com/benforge/bookstack-full-mcp/blob/main/docs/routes.md). Use it to find the MCP tools, the BookStack permissions, and the access of a BookStack REST route.

### MCP Registry

- Add [server.json](https://github.com/benforge/bookstack-full-mcp/blob/main/server.json), the entry that describes this module for the MCP Registry. It links to [Install the ZIP](docs/guide/install.md#install-the-zip).

### Install and tests

- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.

## v0.5.0

### Sign-in and permissions

- Add the `mcp:admin` access for the audit log, accounts, and roles. A tool for them needs `mcp:read` and `mcp:admin`, not `mcp:write`. The consent page lists what this access allows and its risks. See [Give administrative access](docs/guide/connect.md#give-administrative-access).
- Offer only `mcp:read` and `mcp:write` in the metadata of the protected resource and of the authorization server, and in the HTTP 401 challenge of a request without a token. To give a client `mcp:admin`, see [Give administrative access](docs/guide/connect.md#give-administrative-access).
- Keep the scopes that an authorization already has in the HTTP 403 challenge, and add the first missing scope.
- An authorization that a client got before this version has no `mcp:admin`, and a token refresh cannot add it. The client needs a new consent to get it. See [Give administrative access](docs/guide/connect.md#give-administrative-access).

### Audit log

- Add a tool to read the entries of the BookStack audit log. It needs no write access to content. See [Read the audit log](docs/guide/use.md#read-the-audit-log).

### Accounts

- Add tools to list, read, create, update, and delete BookStack accounts, and to give an account its roles. See [Manage accounts](docs/guide/use.md#manage-accounts).

### Roles

- Add tools to list, read, create, update, and delete BookStack roles, with their permissions and members. See [Manage roles](docs/guide/use.md#manage-roles).

### Content

- When an argument has the right type but is not one of its allowed values, list the allowed values in the refusal. This covers the type of a content permission, of a gallery image, and of the parent of an import. The tool returns only the first refusal that it finds.
- When the tool refuses an item of a list that lacks a required field, the refusal names this field, for example the name of a tag.
- When the module cannot place a block of a Markdown page, say "block", not "heading", in the refusal.

### Images

- Check the access to a gallery image, a drawing, or a cover against the image whose stored path is exactly the path of the original image that the module deduces from the URL. A path that the database counts as equal, for example one that differs only in letter case, no longer takes the access of another image.

### Reverse proxies

- Give the internal requests of the tools the client address that BookStack resolves for the request. For the proxy setting and the request count, see [Limit the OAuth requests](docs/guide/install.md#limit-the-oauth-requests).

### Install and tests

- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.

## v0.4.0

### Sign-in and permissions

- Show on the consent page that the client can read revisions and imports, compare revisions, list recycle bin items, and read content permissions. The write scope also says that the client can restore and delete revisions, upload, run, and delete imports, restore and purge recycle bin items, and update content permissions. It warns that BookStack permanently deletes revisions and imports, that a purge permanently deletes items and their contents, and that the client can change the owner and remove access to a book and its contents.
- Keep the scopes of an authorization that a client got before this version. Its `mcp:read` access can use the read tools for revisions, imports, recycle bin items, and content permissions. The change tools for them need `mcp:read` and `mcp:write`, as every change tool does: an authorization with `mcp:write` only gets HTTP 403. The client gets no new consent page, and BookStack still applies the permissions of the account to each call. To show the consent text again, [revoke the authorization](docs/guide/install.md#revoke-authorizations): the client then signs in again.

### Page history

- Add tools to list, read, compare, restore, and delete the revisions of a page. A list or a read gives only the revisions of pages that the account can see. A comparison is with the previous revision of the same page that still exists. When there is none, for example for the first revision, or when the earlier revisions are deleted, the comparison is with empty content. See [Review the history of a page](docs/guide/use.md#review-the-history-of-a-page).
- Require the **View** permission for **Revisions** for each revision tool, and the permission to see the page.
- Restore a revision with the permission to edit the page. BookStack replaces the name and the content of the page with those of the revision, and adds a revision to the page history.
- Delete a revision with the permission to delete the page. BookStack permanently deletes it and skips the recycle bin. BookStack refuses to delete the current revision of a page.
- The permission to edit a page is **Edit** for **Pages**, and the permission to delete it is **Delete** for **Pages**. Each is **All**, or **Own** for a page that the account owns. Permissions set on the page, or inherited from its book or chapter, can override the permissions of the role.
- Give the HTML of a revision as BookStack previews it, and the HTML and the Markdown of the revision as BookStack stores them, not cleaned for display.

### Recycle bin

- Add tools to list the recycle bin, and to restore or purge one item. The list shows the items that someone deleted directly. An item that went to the recycle bin with its book or chapter is not in the list. See [Use the recycle bin](docs/guide/use.md#use-the-recycle-bin).
- Require both **Manage app settings** and **Manage all book, chapter & page permissions**. **Manage permissions on own book, chapter & pages** is not enough.
- Restore the pages of a restored chapter or book, and the chapters of a restored book. This includes the pages and chapters that someone deleted before the chapter or book.
- When the book or chapter that holds the item is also in the recycle bin, a restore of the item restores nothing and removes its entry from the list. Restore the parent first.
- Purge an item and its contents permanently. For each page, a purge also deletes its revisions, comments, and attached files. The images of the page gallery stay in BookStack. A purged shelf does not delete its books.

### Content permissions

- Add tools to read and update the permissions of a shelf, book, chapter, or page. A read gives the owner, the permissions that the item sets for specific roles, and the permissions for the other roles. It does not give inherited permissions. See [Read and change content permissions](docs/guide/use.md#read-and-change-content-permissions).
- Require that the account can see the item, and that it has **Manage all book, chapter & page permissions**, or **Manage permissions on own book, chapter & pages** for an item that the account owns.
- Change the owner, the permissions for specific roles, and the permissions for the other roles. A setting that the client leaves out stays as it is. A list of permissions for roles replaces the whole list, and an empty list removes all of them. BookStack ignores an owner ID that matches no account, and gives no error.
- A change can remove access to a book, its chapters, and their pages.

### Imports

- Add tools to upload, list, read, run, and delete ZIP imports. An import holds a portable ZIP export of a book, chapter, or page. Each tool needs **Import content**. See [Import content from a ZIP file](docs/guide/use.md#import-content-from-a-zip-file).
- Send a ZIP file of up to 1,048,576 bytes that is also within the BookStack upload limit, as for an attached file. BookStack checks the ZIP file when it uploads it and again when it runs the import.
- Run an import to add its content. BookStack adds the content, removes the import and its ZIP file, records the activity, and then gives the new item. If a step after the addition fails, for example the record of the activity, the content exists, the import can be gone, and the client gets an error and no item. Check the content before you run the import again, as [Import content from a ZIP file](docs/guide/use.md#import-content-from-a-zip-file) says. An imported chapter needs a book as its parent. An imported page needs a book or a chapter. A book has no parent.
- Check the permissions of the account when the import runs. For a book, the account needs **All** for **Create** on **Books**. If the book has chapters, it needs **All** for **Create** on **Chapters**. If the book has pages, directly or in its chapters, it needs **Own** or **All** for **Create** on **Pages**.
- For a chapter, the account needs **Create** on **Chapters** in the parent book. For a page, it needs **Create** on **Pages** in the parent book or chapter. A chapter with pages also needs **Create** on **Pages** in the parent book. Each is **All**, or **Own** for a parent that the account owns. Permissions set on the parent can override the permissions of the role.
- For the images of the pages, the account needs **All** for **Create** on **Images**. For the attachments of the pages, it needs **All** for **Create** on **Attachments**.
- When BookStack refuses a run because of the ZIP data, the parent, or the permissions, it adds no content and keeps the import.
- With **Manage app settings**, an account can also list, read, run, and delete the imports of other accounts. Without it, an account sees only its own imports.
- BookStack permanently deletes an import and its ZIP file, and skips the recycle bin.

### Content

- Refuse to append text to a Markdown page when the text adds a link definition that changes how the existing Markdown appears. For example, the definition can turn text in an earlier section into a link.
- Check an append to a Markdown page that is not empty and that changes the number of link definitions, and each section replacement on a Markdown page, with the Markdown rendering of BookStack, including its strikethrough, its list items, and the changes of a BookStack theme.

### Attachments

- For each file that a client sends, refuse base64 text that is longer than the base64 text of 1,048,576 bytes (1,398,104 characters), and decode only its last four characters. The refusal gives the size and the limit. Above this length, text that is not complete base64 with padding, or whose last four characters have unused bits that are not zero, gets the refusal for base64 that is not valid, not the size. The module decodes and checks shorter text in full.

### Images

- When BookStack refuses a change of a book or shelf cover because of its API request limit, the client gets this refusal. The module does not decode the cover first, so the refusal comes also when the file is not a readable image.
- Read an image by a BookStack URL whose path has `.` segments, empty segments, `..` segments, or the image folder twice, as BookStack does for a URL that it accepts. With the restricted secure image storage of BookStack, BookStack can refuse a path that has a `.` segment. For a URL whose `..` segments leave the image folder, the client gets the refusal of BookStack and the module reads no file. For a gallery image, a drawing, or a cover, the account must see the related page, book, or shelf, also when BookStack keeps images in public storage. The module refuses such an image when the account cannot see the related item, or when it is deleted.

### Install and tests

- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.

## v0.3.0

### Sign-in and permissions

- Show on the consent page that the client can read and change attachments, images, and comments. The write scope also says that BookStack permanently deletes comments, images with their thumbnails, and attachments with their files.
- Keep the 10 most recent consent pages of a BookStack session that wait for a decision. A decision on an older consent page gives an error, and the client gets no authorization code.
- Delete the authorizations, codes, and tokens of an account when BookStack deletes the account. If the module cannot delete them, BookStack deletes the account all the same, and the module writes an error with the account ID in the BookStack log. If the BookStack log cannot write, the failure leaves no record: BookStack answers 204 and deletes the account, and the authorizations, codes, and tokens of the account stay.
- Add `php artisan bookstack-full-mcp:purge` to delete the codes and tokens whose expiry date has passed, and the authorizations without a refresh token. A used refresh token that has not expired stays, so its replay still revokes its authorization. See [Delete expired data](docs/guide/install.md#delete-expired-data).
- Record at most the first 2,048 characters of a client ID in the warnings of the module. For a client ID that is a URL, record only its origin and path, without the user information, the query, and the fragment, then keep at most the first 2,048 characters. For example, `https://name@example.test/client` gives `https://example.test/client`.

### Content

- Read the outline of a published page: its top-level headings, without the page text. Read one section of a page, with its subsections.
- Append a paragraph to a published page, replace the body of a section and keep its heading, or replace a text that occurs exactly once on the page, with the same capital letters. Each change records a summary of up to 180 characters in the page history. See [Read or change part of a page](docs/guide/use.md#read-or-change-part-of-a-page).
- In a page with Markdown source, the text to replace must match the source, Markdown formatting included. In a page with only HTML, the text must be in one HTML text node: for example, in `<p>Alpha <strong>Beta</strong></p>`, the module refuses to replace "Alpha Beta".
- Stop a change of part of a page when the page changed after the last read. BookStack can still accept another edit between the last check and the save. Refuse a change to the page includes.
- Refuse a partial edit if BookStack detects a base64 image anywhere in the resulting Markdown.
- Accept images in base64 when creating or editing a whole page in HTML or Markdown. BookStack moves each image to the image gallery of the page when the account has permission to create images. Without this permission, or for an image above the BookStack upload limit, BookStack removes the image from the page and gives no error.

### Comments

- Add tools to list, read, create, update, and delete the comments of the pages that the account can see. A comment read gives its direct replies. A new comment can refer to a selection on the page.
- Reply to a comment. Archive and restore the first comment of a discussion. A reply cannot be archived.
- Require the BookStack permissions to create, edit, or delete comments, also for the author of the comment. BookStack permanently deletes a comment and skips the recycle bin.

### Attachments

- Add tools to list, read, create, update, and delete the files and links attached to pages. Move an attachment to another page, with permission to view and edit both pages.
- Send a file of up to 1,048,576 bytes that is also within the BookStack upload limit. Read a file of up to 1,048,576 bytes. Refuse a file above 1,048,576 bytes with its size and the limit. A file of up to 1,048,576 bytes that is above the BookStack upload limit gets the refusal of BookStack, as through the REST API. Refuse file content that is not valid base64.
- Refuse an attached file or an image that BookStack gives with a length other than its declared length.
- BookStack refuses a link that is not safe to open, for example a `javascript:` link. BookStack permanently deletes an attachment and its file, and skips the recycle bin.

### Images

- Set, replace, and remove the cover image of a book or a shelf from a JPEG, PNG, GIF, WebP, or AVIF file. A cover has the limits of an attached file. Refuse an image that BookStack cannot decode before any change, so the book or shelf keeps its current cover.
- Add tools to list, read, create, update, and delete the images and draw.io drawings of the image gallery of pages. Add a JPEG, PNG, APNG, GIF, WebP, or AVIF image, or a PNG file with draw.io data, to the gallery of a page that the account can edit. An image file has the limits of an attached file.
- Rename an image, with up to 180 characters, or replace its file with a file of the same extension. BookStack permanently deletes an image and its thumbnails, and pages that use it can show a broken link.
- Read the bytes of a gallery image or drawing of up to 1,048,576 bytes by its ID. Read an image of up to 1,048,576 bytes by its BookStack URL: a gallery image, a drawing, a thumbnail, a book or shelf cover, or an avatar. For a gallery image, a drawing, or a cover, the account must see the related page, book, or shelf, also when BookStack keeps images in public storage.

### Install and tests

- Stop the install step before it creates anything when `APP_URL` uses plain HTTP on a host other than `localhost`, `127.0.0.1`, and `[::1]`. In plain HTTP, the codes and the tokens travel in clear text. An upgrade runs this step too. See [Install the module](docs/guide/install.md).
- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.

## v0.2.0

### Sign-in and permissions

- Add BookStack OAuth sign-in. Each MCP call uses the BookStack account that signs in, with the permissions of that account.
- Accept clients from their client metadata document and public clients that the module settings list.
- Send a visitor without a signed-in account to the BookStack sign-in before the consent page, also when BookStack has public access. After the sign-in, the visitor goes back to the same request.
- Show on the consent page what each scope that the client asks for lets it do. One decision approves or denies all the scopes of the request.
- Accept only HTTPS redirect URIs. Accept plain HTTP redirect URIs on a loopback host only for the clients listed in `native_client_ids`. Only their port can change. Refuse redirect URIs with a control character.
- Revoke the entire authorization when a client revokes an access or refresh token, or reuses a replaced refresh token.
- Add `php artisan bookstack-full-mcp:revoke` to revoke authorizations and unused authorization codes for one account, with an optional client filter.
- Limit the OAuth authorization, consent, token, and revocation requests to 30 per minute for each client address. The count stays exact when several PHP workers serve requests at the same time.
- Refuse a client metadata document that takes more than 5 seconds from the start of the connection to the end of the document. The name resolution is part of these 5 seconds when the PHP `curl` extension uses an asynchronous resolver.
- Refuse a client metadata response without `Content-Length` or the chunked transfer coding, and a response that ends before its end. Keep a valid document in the BookStack cache for 5 minutes.

### Content

- Add tools to list, read, create, update, and delete pages, chapters, books, and shelves. A deleted page, chapter, book, or shelf goes to the BookStack recycle bin. A deleted chapter takes its pages with it, and a deleted book takes its chapters and pages with it. A deleted shelf goes alone, and its books stay available.
- Move a page into another book or chapter, and move a chapter with its pages into another book.
- Set the tags of pages, chapters, books, and shelves. Set the ordered books of a shelf.
- Search all the content, or the content of one book or chapter. List the tag names and the values of one tag name.

### Exports

- Export pages, chapters, and books as HTML, plain text, and Markdown text.
- Give the PDF and ZIP export of a published page, a chapter, or a book as a link to the native BookStack download.
- Refuse an HTML, plain text, or Markdown export larger than 1 MiB.

### Install and tests

- Provide a BookStack theme module and a repeatable command to set up module data.
- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.
