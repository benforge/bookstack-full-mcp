# Manage chapters and move content

Use the chapter tools to list, read, create, change, delete, and export chapters, and to move pages and chapters.
Each call uses your BookStack account. All tools need `mcp:read` and **Access system API**.
To use the write tools, also grant `mcp:write`. See [write consent](connect.md#choose-write-access).

## Find the tools

Ask your client to list the tools of the BookStack server.
For each tool, the server gives its description and the arguments that it accepts.
The names of the chapter tools start with `bookstack_chapters_`.
To move a page, use `bookstack_pages_update`. To move a chapter, use `bookstack_chapters_update`.

## Check the BookStack permissions

BookStack checks the role, ownership, and content permissions of the account on each call.
The account must have these content permissions:

- To list or read a chapter: view the chapter. A chapter read lists only the pages that the account can view.
- To create a chapter: view the book and create chapters in it.
- To change a chapter: view and update the chapter.
- To delete a chapter: view and delete the chapter.
- To move a page: update and delete the page, and create pages in the new chapter or book.
- To move a chapter: update and delete the chapter, and create chapters in the new book.
- To export a chapter: view the chapter. The role must also have **Export content**.

See [roles and permissions](https://www.bookstackapp.com/docs/user/roles-and-permissions/).

## Create a chapter with tags

Give these arguments to `bookstack_chapters_create`:

```json
{
  "book_id": BOOK_ID,
  "name": "Install",
  "description": "Steps to install the product.",
  "tags": [{"name": "Topic", "value": "Install"}, {"name": "Reviewed"}]
}
```

Replace `BOOK_ID` with the ID of the book.

See [Set tags](organization.md#set-tags) to change or remove tags.

## Delete a chapter

`bookstack_chapters_delete` sends the chapter and all its pages to the BookStack recycle bin, as one deletion.
Restore the chapter there to get its pages back.

## Export a chapter

Give the chapter ID to one of these tools: `bookstack_chapters_export_html`, `bookstack_chapters_export_pdf`,
`bookstack_chapters_export_plaintext`, `bookstack_chapters_export_markdown`, or `bookstack_chapters_export_zip`.

```json
{"id": CHAPTER_ID}
```

The export contains only the pages of the chapter that the account can view.
When the chapter does not exist or the account cannot view it, the tool error gives `BookStack returned HTTP 404`.
When the role does not have **Export content**, the tool error gives `BookStack returned HTTP 403`.
To save the file, see [Retrieve an export](pages.md#retrieve-an-export).

## Move a page or a chapter

To move a page into a chapter, give these arguments to `bookstack_pages_update`:

```json
{"id": PAGE_ID, "chapter_id": CHAPTER_ID}
```

To move a page to the top level of a book, give `book_id` in place of `chapter_id`:

```json
{"id": PAGE_ID, "book_id": BOOK_ID}
```

To move a chapter and its pages to a book, give these arguments to `bookstack_chapters_update`:

```json
{"id": CHAPTER_ID, "book_id": BOOK_ID}
```

Replace `PAGE_ID`, `CHAPTER_ID`, and `BOOK_ID` with the IDs of the item to move and of its new parent.
If you give both `chapter_id` and `book_id` to `bookstack_pages_update`, the page moves into the chapter.
A move can include other changes, for example a new name. If the parent does not change, BookStack applies only the other changes.
After a move, BookStack changes the links in other pages to the new URLs of the moved items.

BookStack refuses a move when the account cannot change the item or cannot create content in the new parent.
After a refusal, the item and its pages stay in place.
When the account cannot view the new parent, or the parent does not exist, the tool error gives the BookStack status:

- For a page, `BookStack returned HTTP 404`.
- For a chapter, `BookStack returned HTTP 500`.
