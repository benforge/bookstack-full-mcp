# Read, change, and export pages

Each call uses your BookStack account. All tools need `mcp:read` and **Access system API**.
BookStack checks the account's role, ownership, and content permissions on each call.
To use the three write tools, also grant `mcp:write`. See [write consent](connect.md#choose-write-access).

| Tool | Arguments | BookStack content permission |
| --- | --- | --- |
| `bookstack_pages_list` | Optional `count`, `offset`, `sort`, `filter` | View each returned page |
| `bookstack_pages_read` | Integer `id` | View the page |
| `bookstack_search` | `query`, optional `page` and `count` | View each returned item |
| `bookstack_pages_export_html` | Integer `id` | View the page and **Export content** |
| `bookstack_pages_export_pdf` | Integer `id` | View the page and **Export content** |
| `bookstack_pages_export_plaintext` | Integer `id` | View the page and **Export content** |
| `bookstack_pages_export_markdown` | Integer `id` | View the page and **Export content** |
| `bookstack_pages_export_zip` | Integer `id` | View the page and **Export content** |
| `bookstack_pages_create` | `name`, integer `book_id` or `chapter_id`, and `html` or `markdown` for content | View the parent and create pages there |
| `bookstack_pages_update` | Integer `id` and the fields to change from `name`, `html`, and `markdown` | View and update the page. To move it, see [Move a page or a chapter](chapters.md#move-a-page-or-a-chapter) |
| `bookstack_pages_delete` | Integer `id` | View and delete the page |

See [BookStack v26.12.1 REST routes](https://github.com/BookStackApp/BookStack/blob/v26.12.1/routes/api.php)
and [roles and permissions](https://www.bookstackapp.com/docs/user/roles-and-permissions/).

## Search within a book or chapter

List books or chapters in your client and copy the ID of the item you want to search.
Use the search tool for that book or chapter. Give it the integer `id` and a BookStack `query`.

Use the book search to find visible chapters and pages in that book.
Use the chapter search to find visible pages in that chapter.
A filter such as `{type:page}` can narrow the results.

Set `count` from 1 to 100 to limit each page. Set `page` to 1 for the first page.
Increase `page` to see the next results. The `total` field counts all matches in the requested scope.

## Try a page cycle

1. Ask an administrator to prepare two sample books and a chapter in the second book. Get their IDs.
2. With read access only, try to create a sample page. Verify the refusal and the absence of the page in BookStack.
3. Grant write consent. Create a page with `book_id` and `html` in the first book.
4. Create another page with `chapter_id` and `markdown` in the second book. Save both returned page IDs.
5. Read each page. Update each page by ID. Read each page again and check that its ID and parent stay the same.
6. Export a sample page in each format. Check the returned text or file.
7. Delete the two sample pages by ID. Check the success result and the two entries in the BookStack recycle bin.

Use BookStack to inspect parents and the recycle bin. Restore sample pages there if you have permission.
If a write times out, check the page in BookStack before you repeat the call.

See [Set tags](organization.md#set-tags) to add, change, or remove tags on a page.

## Retrieve an export

Use these steps for the export of a page, a [chapter](chapters.md#export-a-chapter), or a [book](organization.md#export-a-book).

HTML, plain text, and Markdown exports come as text in the tool result. Ask the client to save the text in a file.

To get a PDF or ZIP file, use the export menu of BookStack:

1. In a web browser, sign in to BookStack with an account that can view the item. The role of the account must have **Export content**.
2. Open the page, the chapter, or the book.
3. Select **Export**, then select **PDF File** or **Portable ZIP**.

The browser downloads the file. The file contains only the content that the account can view.

The PDF and ZIP tools give the file in Base64 in the `structuredContent` of the tool result.
The server returns an export of 1,048,576 bytes or less. For a larger export, use the export menu.
See [BookStack export formats](https://www.bookstackapp.com/docs/user/export-import/#exporting).
