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

These steps apply to the exports of a page, a [chapter](chapters.md#export-a-chapter), and a [book](organization.md#export-a-book).
HTML, plain text, and Markdown return the export as text in the MCP tool result.
If your client exposes the result, save the text as `.html`, `.txt`, or `.md`.

For PDF and ZIP, copy the `structuredContent` object from the raw MCP result into a private file named `export.json`.
Use the original object with all four fields.

| Field | Value |
| --- | --- |
| `mimeType` | `application/pdf` or `application/zip` |
| `size` | Byte count before Base64 encoding |
| `sha256` | Hexadecimal SHA-256 of the file bytes |
| `base64` | File bytes encoded in Base64 |

Run this command in the private folder that holds `export.json`. It needs Python 3.
It checks the size and SHA-256 before it writes `export.pdf` or `export.zip`.
It does not replace a file that has the same name. Move or rename the file before the next export.
Open the resulting PDF in a PDF viewer or list the ZIP contents in your archive tool.

```sh
python3 - <<'PY'
import base64
import hashlib
import json
from pathlib import Path

with Path("export.json").open() as source:
    export = json.load(source)

suffixes = {"application/pdf": ".pdf", "application/zip": ".zip"}
suffix = suffixes.get(export["mimeType"])
if suffix is None:
    raise SystemExit("Unexpected export type")

data = base64.b64decode(export["base64"], validate=True)
if len(data) != export["size"] or hashlib.sha256(data).hexdigest() != export["sha256"]:
    raise SystemExit("Export size or SHA-256 does not match")

with Path("export" + suffix).open("xb") as target:
    target.write(data)
print("Saved export" + suffix)
PY
```

The server allows up to 1,048,576 bytes per export before Base64 encoding.
BookStack generates the export before the module checks this limit.
A client can have a smaller result limit or omit the raw tool result.
The module provides the result in the MCP response. File attachments and protected download links are unavailable in 0.1.
If your client cannot expose all the data, use the export menu of the page, chapter, or book in BookStack with the same account.
See [BookStack export formats](https://www.bookstackapp.com/docs/user/export-import/#exporting).
