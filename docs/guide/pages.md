# Work with pages

Use this page to read, search, change, and export BookStack pages from your client.
Ask the client in your own words.

BookStack checks the role, the ownership, and the content permissions of your account on each call.
See [BookStack roles and permissions](https://www.bookstackapp.com/docs/user/roles-and-permissions/).

## Read and search

You need view permission on the page. Give the client a page ID or a search query, for example:

```text
Search BookStack for pages about backups.
```

The search uses the [BookStack search syntax](https://www.bookstackapp.com/docs/user/searching/).

## Change a page

You need `mcp:write` and the BookStack permission for the change. See [give write access](connect.md#give-write-access).

- To create a page, give its name, its content in HTML or Markdown, and the ID of a book or a chapter.
- To change a page, give its ID and the new name or content.
- To delete a page, give its ID. BookStack moves the page to its recycle bin.

If a change times out, check the page in BookStack before you ask again.

## Export a page

You need the **Export content** permission and view permission on the page.

For HTML, plain text, and Markdown, the client gets the export as text. Ask the client to save it in a file.

For PDF and ZIP, the page must be published. The client gets a link to the export in BookStack:

1. Ask the client for the PDF or ZIP export of the page.
2. Open the link in a web browser that is signed in to the same BookStack site, with an account that can export the page.

BookStack makes the file again when you open the link, and checks the permissions of the browser account.

For a draft page, the client gets no link, because BookStack has no web export for a draft.
The author of the draft decides when to publish it.

The module accepts an export of 1,048,576 bytes or less. For a larger page, use the export menu of the page in BookStack.
See [BookStack export formats](https://www.bookstackapp.com/docs/user/export-import/#exporting).
