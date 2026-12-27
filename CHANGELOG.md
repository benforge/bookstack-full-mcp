# Changelog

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
