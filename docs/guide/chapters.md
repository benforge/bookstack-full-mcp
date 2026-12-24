# Manage chapters and move content

Use these tools to list, read, create, change, and delete chapters, and to move pages and chapters.
Each call uses your BookStack account. All tools need `mcp:read` and **Access system API**.
To use the write tools, also grant `mcp:write`. See [write consent](connect.md#choose-write-access).

| Tool | Arguments | BookStack content permission |
| --- | --- | --- |
| `bookstack_chapters_list` | Optional `count`, `offset`, `sort`, `filter` | View each returned chapter |
| `bookstack_chapters_read` | Integer `id` | View the chapter. The result lists the pages that you can view |
| `bookstack_chapters_create` | Integer `book_id`, `name`, optional `description` or `description_html`, and `tags` | View the book and create chapters there |
| `bookstack_chapters_update` | Integer `id` and the fields to change from `book_id`, `name`, `description`, `description_html`, and `tags` | View and update the chapter |
| `bookstack_chapters_delete` | Integer `id` | View and delete the chapter |

A chapter name has 1 to 255 characters. A plain text description has at most 1,900 characters.
An HTML description has at most 2,000 characters. If you give both, BookStack keeps `description_html`.

## Set tags

Give `tags` as a list of objects with a `name` and an optional `value`:

```json
[{"name": "Topic", "value": "Install"}, {"name": "Reviewed"}]
```

On an update, the list replaces all tags of the chapter. To remove all tags, give an empty list.
To keep the tags, omit `tags`. BookStack ignores a tag with an empty name.

## Delete a chapter

`bookstack_chapters_delete` sends the chapter and all its pages to the BookStack recycle bin, as one deletion.
Restore the chapter there to get its pages back.

## Move a page or a chapter

| Move | Tool | Arguments | BookStack content permission |
| --- | --- | --- | --- |
| A page into a chapter | `bookstack_pages_update` | Integer `id` and `chapter_id` | Update and delete the page. Create pages in the chapter |
| A page to the top level of a book | `bookstack_pages_update` | Integer `id` and `book_id` | Update and delete the page. Create pages in the book |
| A chapter and its pages to a book | `bookstack_chapters_update` | Integer `id` and `book_id` | Update and delete the chapter. Create chapters in the book |

If you give both `chapter_id` and `book_id` to `bookstack_pages_update`, the page moves into the chapter.
A move can include other changes, for example a new name. If the parent does not change, BookStack only applies the other changes.

BookStack refuses a move when the account cannot change the item or cannot create content in the new parent.
After a refusal, the item and its pages stay in place.
A move to a chapter or a book that the account cannot view gives a "not found" error.

After a move, BookStack changes the links in other pages to the new URLs of the moved items.
See [roles and permissions](https://www.bookstackapp.com/docs/user/roles-and-permissions/).
