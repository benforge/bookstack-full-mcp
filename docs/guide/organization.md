# Manage books and shelves

Use the BookStack tools to list, read, create, change, and delete books and shelves, and to export books.

Ask your client to list the tools of the BookStack server. Use the tool catalog for the arguments of each operation.
BookStack checks the permissions of your account on each call.
Before you create, change, or delete content, [grant write access](connect.md#choose-write-access).

## Put books on a shelf

Read the shelf to get the IDs of its visible books.
When you create or change a shelf, give an ordered list of book IDs in `books`.
On a change, this list replaces the links to books you can view.
BookStack keeps links to books you cannot view and skips IDs for books you cannot view or that do not exist.

Omit `books` to keep the links. Give an empty list to remove all links to visible books.

## Find tags

Ask your client to list tag names or list the values for one tag name.
For values, give the full tag name in `name`.
BookStack counts only tags on content that your account can view.

Use the `filter` argument to narrow the results.
For names, filter the `name` field, for example `{"name:like": "Topic%"}`.
For values, filter the `value` field, for example `{"value:like": "Install%"}`.
Use `count` and `offset` to page through the results. Use `sort` to set the order.

## Set tags

To set tags when you create or change a book, shelf, chapter, or page, give a list of tag objects in `tags`.

```json
{"tags": [{"name": "Topic", "value": "Install"}, {"name": "Reviewed"}]}
```

Each tag needs a name. You can omit its value.
On a change, the list replaces all tags. Omit `tags` to keep them, or give an empty list to remove them.

## Export a book

In the tool list of the server, find the book export tool of the format that you want.
The names of the book export tools start with `bookstack_books_export_`. Give the tool the book ID:

```json
{"id": BOOK_ID}
```

Replace `BOOK_ID` with the ID of the book.

The account must be able to view the book, and its role must have **Export content**.
The export contains only the chapters and pages of the book that the account can view.
When the book does not exist or the account cannot view it, the tool error gives `BookStack returned HTTP 404`.
When the role does not have **Export content**, the tool error gives `BookStack returned HTTP 403`.
A book export can be larger than the export limit of the server.
To get the file, or to export a large book, see [Retrieve an export](pages.md#retrieve-an-export).

## Delete a book or shelf

When you delete a book, BookStack sends the book, its chapters, and its pages to the recycle bin.
The book no longer appears on shelves.
When you delete a shelf, its books remain available. The shelf no longer appears on those books.
