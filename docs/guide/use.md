# Use BookStack from your client

Ask your connected client to find, change, organize, export, import, attach, delete, restore, or purge content in BookStack. Use the names you see in BookStack. If two items have the same name, also give the book or chapter name.

Your BookStack role needs **Access system API**. BookStack also checks the permissions of your account on each item. For changes to content, [give the client write access](connect.md#give-write-access). See [BookStack roles and permissions](https://www.bookstackapp.com/docs/user/roles-and-permissions/).

## Find and read

```text
Find pages about backups in the Operations book.
```

```text
Read the Restore checklist page in the Operations book.
```

The client lists matching pages or reads the page you named. You need permission to view the content. BookStack includes only the items you can see. You can also ask to search all of BookStack or to search inside one chapter.

## Create and modify

```text
In the Draft procedures chapter of the Operations book, create a page called Backup rotation with the text "Keep seven daily copies."
```

```text
Rename the Restore checklist page in the Operations book to Restore procedure. Use "Clarify the title" as the change summary.
```

BookStack saves the new page in the chapter or changes the existing page. To create a page or chapter, you need permission to view its parent and create that type of item there. To create a book or a shelf, your role needs permission to create books or shelves. To modify an item, you need permission to view and edit it. If a change times out, check BookStack before you ask again.

You can include a change summary when you create or edit a page. Use 1 to 180 characters. Include at least one visible character.

You can set a default page template when you create or edit a chapter. Choose a template you can see.

```text
Use the Procedure template as the default for the Draft procedures chapter in Operations.
```

```text
Remove the default template from the Draft procedures chapter in Operations.
```

You can also request a sort priority for a page or chapter. BookStack can change the priority when it sorts the book.

## Read or change part of a page

Ask for the outline of a long page to see its headings without the page text.

```text
Show the outline of Restore checklist. Read only the Setup section.
```

The outline omits headings inside another block, such as a list, a table, or a quote. A section includes its subsections. If two headings have the same title, tell the client which one to use.

After you edit a Markdown page, ask the client to read the outline again before it selects a section.
A link that pointed to one heading can now point to another heading whose title starts with the same words.

```text
Append "Check the backup date." to Restore checklist.
```

```text
Replace the Setup section in Restore checklist with "Connect the spare drive." Keep the heading.
```

On a page with only HTML, the client replaces the section body with one paragraph of plain text.

On a Markdown page, the client cannot replace a section if the page or the replacement text contains raw HTML.
This includes HTML headings such as `<h2>Setup</h2>` and inline tags such as `<kbd>Enter</kbd>`.
You can still ask the client to replace an exact piece of text, as in the example below.

The client refuses a replacement that changes how content outside the section appears.
For example, an unclosed code block or HTML comment can hide the next heading from the outline.
The client also refuses to append a link definition if the added text changes how existing Markdown appears.
For example, adding a link definition can turn text in an earlier section into a link.
If the client refuses the change, the page and its revision number stay the same.

If you append an item to a list on a Markdown page, BookStack can show the whole list with more space between the items.

```text
In Restore checklist, replace "seven daily copies" with "ten daily copies".
```

BookStack records a summary of each change. The text to replace must occur exactly once. Use the same capital letters.
If the page has Markdown source, include the Markdown formatting in the text to find. Use Markdown for the new text.
If the page contains only HTML, select text with the same formatting throughout. Use plain text even if BookStack shows the Markdown editor.
On an empty page, use Markdown in the Markdown editor and plain text in the visual editor.
Keep all page includes. The client cannot change them with these requests.

Before it saves a partial change, the client checks the entire Markdown page with the change in place.
If BookStack would treat any text as a base64 image, the client refuses the change.
BookStack could otherwise replace the same text elsewhere on the page.
Ask the client to [add the image to the page gallery](#use-images-and-drawings). Then use its URL in the Markdown.
If you ask the client to edit the whole page, BookStack still replaces every copy of the image data URI.
This includes copies in code blocks.

If the page changed since the last read, the client stops. Ask it to read the page again before you retry.
BookStack can still accept another edit between the last check and the save.

## Review the history of a page

```text
List the revisions of the Restore procedure page.
```

```text
Show me what changed in the last revision of the Restore procedure page.
```

```text
Restore the Restore procedure page to the revision from Monday.
```

```text
Delete the oldest revision of the Restore procedure page.
```

Your role needs the **View** permission for **Revisions**. You also need permission to view the page. BookStack lists only the revisions of pages you can see.
The client compares a revision with the previous revision of the same page that still exists. If there is none, for example for the first revision, or when the earlier revisions are deleted, it compares with empty content.

To restore a revision, you also need permission to edit the page. BookStack replaces the name and content of the page with the revision and adds a new revision to the page history.

To delete a revision, you also need permission to delete the page. **BookStack permanently deletes the revision.** It does not go to the recycle bin. BookStack does not delete the current revision of a page.

## Discuss a page in comments

```text
List the comments on the Restore procedure page. Read the question about backups and its replies.
```

```text
Add a comment to the Restore procedure page asking when we last tested the backup.
```

```text
Reply to the comment about backups with "We tested the backup on Monday."
```

```text
Change Monday to Tuesday in my reply.
```

```text
Archive the comment that started the discussion about backups.
```

You can read comments only on pages you can see. You need permission to create comments to post a question or reply.
You need permission to edit a comment to change its text, archive it, or restore it.
You can archive and restore only the first comment in a discussion. You cannot archive a reply.
To find your own comments and replies, the client can read the name of your account.

## Organize

```text
Move the Restore procedure page in the Operations book into the Recovery chapter of that book.
```

```text
Add the Operations book to the Team guides shelf. Keep the other books in their current order.
```

```text
Set the Topic tag on the Restore procedure page in the Operations book to Recovery. Keep its other tags.
```

- A page or chapter moves with its content. You need permission to update and delete the item. You also need permission to view the destination and create that type of item there.
- The book appears on the shelf. You need permission to edit the shelf and view the book. BookStack preserves links to books you cannot view.
- The page gets the requested tag value. You need permission to edit the page. Tell your client which tags to keep when you change tags. See [BookStack tags](https://www.bookstackapp.com/docs/user/tags/).

## Attach files and links

```text
Attach the file restore-log.txt to the Restore procedure page in the Operations book. Call it Last restore log.
```

```text
Attach a link to https://status.example.com to the Restore procedure page in the Operations book. Call it Service status.
```

```text
Read the Last restore log attachment of the Restore procedure page in the Operations book.
```

- The page shows the file or the link in its attachments. To read an attachment, you need permission to view its page. To attach, change, or delete an attachment, you need permission to view and edit the page. Your role also needs the matching permission for attachments.
- The client can send a file of up to 1,048,576 bytes that is also within the upload limit of BookStack. Your BookStack administrator sets this limit, and it can be lower. BookStack applies the same limit when you attach a file in the page.
- For a file above 1,048,576 bytes that is within the BookStack limit, open the page in BookStack and attach the file there. For a file above the BookStack limit, make the file smaller.
- The client can read files of up to 1,048,576 bytes. For a larger attached file, open the page in BookStack and download the file there.
- An attachment name can have up to 255 characters, and a link up to 2,000 characters.
- BookStack refuses links that are not safe to open, for example a link that runs a script.
- To move an attachment to another page, you also need permission to view and edit that page.

See [BookStack attachments](https://www.bookstackapp.com/docs/user/attachments/).

## Add images

```text
Use the file team-logo.png as the cover image of the Operations book.
```

```text
Remove the cover image of the Team guides shelf.
```

```text
Add the diagram restore-flow.png to the Restore procedure page in the Operations book, after the first paragraph.
```

- The book or shelf shows the file as its cover image. You need permission to edit the book or shelf. The file must be a JPEG, PNG, GIF, WebP, or AVIF image.
- The client cannot send a cover image above one of two limits: the limit of the module, 1,048,576 bytes, and the upload limit of BookStack. These are the limits of [attached files](#attach-files-and-links). The module also refuses an image that BookStack cannot read, for example an incomplete file. In each case, the book or shelf keeps its current cover.
- The client puts the image in the page content. BookStack saves it in the image gallery of the page. Your role needs permission to create images.
- Without permission to create images, BookStack saves the page without the image and gives no error. BookStack also removes an image above its upload limit from the page. After the change, open the page and check the image.

## Use images and drawings

You can list the images on pages you can see and ask your client to show one.

```text
List the images from the Restore procedure page. Show me the network diagram and its details.
```

Give your client an image URL from BookStack. For a gallery image or drawing, you need permission to view the page.
For a book or shelf cover, you need permission to view the book or shelf.
You can also use the URL of an uploaded avatar.

```text
Show me the book cover at https://books.example.com/uploads/images/cover_book/2026-01/recovery.png
```

To add a drawing, give your client the file and the page name.

```text
Add network.png to the gallery for the Restore procedure page as a draw.io drawing.
```

Use a PNG file with the drawing data for draw.io. For other images, use JPEG, PNG, APNG, GIF, WebP, or AVIF.
Adding an image to the gallery leaves the page text unchanged.

```text
Rename the network diagram to Recovery network. Replace its file with recovery.png.
```

Keep the same file extension when you replace the file. The image name can have up to 180 characters.
Your client can read an image of up to 1,048,576 bytes. Gallery uploads have the same two size limits as [cover images](#add-images).

```text
Delete the Recovery network image from the gallery.
```

You need permission to edit the page and to add, change, or delete images for each action.
**BookStack permanently deletes the image and its thumbnails.** Pages that use the image can show a broken link.

## Export

```text
Give me a PDF download link for the Restore procedure page in the Operations book.
```

```text
Give me a ZIP download link for the Recovery chapter in the Operations book.
```

```text
Give me a PDF download link for the Operations book.
```

You need permission to view the item and your role must have **Export content**. PDF and ZIP exports of pages, chapters, and books give you a link, including for large files. Draft pages have no export link.

Open the link in a browser signed in to the same BookStack site. The browser account also needs permission to view and export the item. BookStack builds the file with the content that the browser account can see.

You can also open the item in BookStack, select **Export**, then select **PDF File** or **Portable ZIP**.

```text
Export the Restore procedure page in the Operations book as Markdown.
```

HTML, plain text, and Markdown come back as text. The client can receive up to 1,048,576 bytes per text export. For a larger text export, use **Export** in BookStack. See [BookStack export formats](https://www.bookstackapp.com/docs/user/export-import/#exporting).

To add a ZIP export to BookStack, see [Import content from a ZIP file](#import-content-from-a-zip-file).

## Import content from a ZIP file

You can add a book, chapter, or page from a **Portable ZIP** export of BookStack. The export can come from this BookStack site or from another one. Your role needs **Import content**.

```text
Upload the ZIP file operations-book.zip as an import.
```

```text
List my imports. Show me what the Operations book import contains.
```

BookStack checks the ZIP file when you upload it, and keeps it as a pending import. Check the name and the contents before you run the import.

```text
Run the import of the Operations book.
```

```text
Run the import of the Recovery chapter into the Operations book.
```

```text
Run the import of the Restore procedure page into the Recovery chapter of the Operations book.
```

- To run the import, you need permission to create each kind of content that the ZIP file holds. BookStack shows these permissions as **Create** for **Books**, **Chapters**, **Pages**, **Images** and **Attachments** in the asset permissions of a role. A chapter goes into a book. A page goes into a book or a chapter.
  - To import a book, you need permission to create books. If the book has chapters, you also need **All** for **Create** on **Chapters**. If it has pages, directly or in its chapters, you also need **Own** or **All** for **Create** on **Pages**.
  - To import a chapter, you need permission to create chapters in the book that you choose. If the chapter has pages, you also need permission to create pages in that book.
  - To import a page, you need permission to create pages in the book or chapter that you choose.
  - If a page in the ZIP file has images, you also need permission to create images. If a page in the ZIP file has attachments, you also need permission to create attachments.
- BookStack adds the content, then removes the import.
- If BookStack refuses the run because of the parent that you choose or your permissions, it adds nothing and keeps the import.
- If the run fails for another reason, BookStack can have added the content and removed the import. Check the content and your pending imports before you try again. Another import of the same ZIP file adds a second copy of the content.
- You see only your own imports. With **Manage app settings**, you also see, run, and delete the imports of other accounts.
- The client can send a ZIP file of up to 1,048,576 bytes that is also within the upload limit of BookStack. Your BookStack administrator sets this limit, and it can be lower. Images and attachments make a ZIP file large.
- For a ZIP file above 1,048,576 bytes that is within the upload limit of BookStack, open **Books** in BookStack, select **Import**, and upload the file there.
- BookStack refuses a ZIP file above its upload limit. Make the ZIP file smaller, for example with an export of one chapter instead of the full book, or ask your BookStack administrator to increase the limit.

```text
Delete the import of the Operations book.
```

**BookStack permanently deletes the import and its ZIP file.** It does not go to the recycle bin. See [BookStack import](https://www.bookstackapp.com/docs/user/export-import/).

## Read and change content permissions

Read the permissions before you change them.

```text
Show me the owner and permissions set on the Operations book.
```

You must be able to view the shelf, book, chapter, or page and manage its permissions.
Your role needs **Manage all book, chapter & page permissions** or, for items you own, **Manage permissions on own book, chapter & pages**.

The client shows the owner, the permissions set for specific roles, and the fallback for other roles.
When the item inherits permissions, the result does not show the inherited rights.

```text
Let the Support role view the Operations book. Keep all other permissions as they are.
```

You can also change the owner or ask BookStack to inherit permissions again.
To help you choose, the client can list the accounts that can become the owner, and the roles that you can give permissions to.
The list gives every role except Admin, and at most 20 accounts. Both are sorted by name.
To find another account, ask the client to search for a part of its name.
This list needs one of these two permissions, or **Manage users**.
The guest account cannot get this list, even with these permissions.
**A change to a book or chapter can remove access to its pages.** This includes your own access.
Ask the client to keep the roles you still need when it changes the role permissions.
If you ask the client to remove all role permissions, BookStack removes the permissions that this item sets for specific roles.
The other roles follow the fallback permissions of the item. Without fallback permissions, they follow the permissions that the item inherits, then the permissions of their role.
The Admin role keeps its access.

## Delete

```text
Delete the Backup rotation page from the Draft procedures chapter of the Operations book.
```

```text
Delete my reply about the backup test on the Restore procedure page.
```

You need permission to view and delete the item. **BookStack permanently deletes comments and replies.**

BookStack sends deleted pages, chapters, books, and shelves to the recycle bin. When you delete a book or chapter, its contents go with it. When you delete a shelf, its books remain available. When you delete an attachment, BookStack removes it and its file permanently. It does not go to the recycle bin. To delete a page revision, see [Review the history of a page](#review-the-history-of-a-page). To delete an account, see [Manage accounts](#manage-accounts). See [BookStack recycle bin](https://www.bookstackapp.com/docs/admin/other-config/#recycle-bin-lifetime).

## Use the recycle bin

To list, restore, or purge items, your role needs both **Manage app settings** and **Manage all book, chapter & page permissions**.

```text
Show me the items in the recycle bin.
```

Check the item name and deletion date before you ask for a change.

```text
Restore the Recovery chapter I deleted today from the Operations book.
```

BookStack restores the chapter and its pages. If the book is also in the recycle bin, restore the book first.
If you restore an item while its parent is in the recycle bin, BookStack restores nothing and removes the item from the recycle bin. The item stays deleted. When you restore the parent, BookStack also restores the deleted items inside it.

**A purge permanently deletes the item and its contents.** You cannot restore them from the recycle bin.

```text
Purge the Old procedures chapter I deleted yesterday from the Operations book.
```

## Read the instance details and the API documentation

```text
Which version of BookStack does this site run?
```

```text
Read the BookStack API documentation and tell me which fields a page has.
```

The client can read the details of the BookStack instance: the version, the instance identifier, the application name, the address of the logo, and the base address of the site.
BookStack gives no logo address when the logo is turned off.
The version, the instance identifier, and the base address describe your installation.
Share them only with people who may know them.
The client can also read the complete API documentation that BookStack publishes. It is long, so ask the client a precise question about it.
You need **Access system API** in BookStack and no other permission.
The client needs only `mcp:read`. Reading changes nothing in BookStack.

## Read the audit log

```text
Show the ten most recent entries in the BookStack audit log.
```

```text
Show the next ten entries for page updates only, most recent first.
```

The client can show the action, time, account, and IP address that BookStack recorded for each event.
You need both **Manage app settings** and **Manage users** in BookStack.
Give the client [administrative access](connect.md#give-administrative-access) (`mcp:admin`) with `mcp:read`.
You can read the log without giving the client write access to content.
BookStack checks both permissions each time you read the log.

## Manage accounts

```text
List the accounts in BookStack whose email address ends with @example.com.
```

```text
Create an account for Dana Smith with the email address dana@example.com and give it the Support role.
```

```text
Rename the account dana@example.com to Dana Jones and add the Editors role.
```

```text
Delete the account dana@example.com. Give the content that Dana owns to Sam Lee.
```

You need the **Manage users** permission in BookStack.
Give the client [administrative access](connect.md#give-administrative-access) (`mcp:admin`) with `mcp:read`.
You can manage accounts without giving the client write access to content.
BookStack checks your permission each time. BookStack gives you the permissions of all your roles together. When no role of your account gives **Manage users**, BookStack refuses the next request to manage accounts. BookStack also refuses the next request to read the [audit log](#read-the-audit-log). Every other request still needs **Access system API** and its own BookStack permissions. To suspend all MCP access, see [Stop access](connect.md#stop-access).

The client can list the accounts and show the name, email address, last activity, and avatar of each one.
It can also show the roles of one account and the name that an external sign-in system gives to it.
Ask for a password only when you create or change an account. BookStack asks for at least 8 characters.
The password does not appear in a result, an error, or a log. It stays in your conversation with the client.
To let the person choose their own password, ask the client to send an invitation. BookStack must be able to send email.

Role changes apply from the next request.
**An update can give the administrator role to any account, including your own.**
If you remove from your own account the last role that gives you the **Manage users** permission, BookStack refuses the next request of the client to manage accounts. If another role of your account still gives **Manage users**, your account keeps it. If the removed role was the only one that gave **Access system API**, BookStack refuses the next request of the client, also to manage accounts. See [Stop access](connect.md#stop-access).

**BookStack permanently deletes the account.**
Ask the client to give the content of the account to another account, or the content has no owner.
Check that the other account exists before you delete.
If the client names an account that does not exist, BookStack still deletes the account, and the content has no owner, as if you had not named one.
BookStack refuses to delete the last administrator, to remove its administrator role, or to delete the guest account.
BookStack does not refuse to delete your own account.
BookStack also refuses invalid data and a duplicate email address.
After each of these refusals, nothing changes.
Another error during an update can change the account.
For example, if a role does not exist, BookStack can already have removed the previous roles of the account.
It then shows an error and records nothing in the audit log.
After an error, ask the client to show the roles of the account again.
For each action that succeeds, the audit log shows your account as the author of the change.

## Manage roles

To list, read, create, change, or delete roles, you need **Manage roles & role permissions** in BookStack.

Give the client [administrative access](connect.md#give-administrative-access) (`mcp:admin`) with `mcp:read`.
To choose a role for the permissions of a shelf, book, chapter, or page, you need neither this permission nor administrative access. See [Read and change content permissions](#read-and-change-content-permissions).

```text
List the roles. Show me the permissions and members of the Support role.
```

Read the role before you change it. A list of permissions replaces the entire list.
BookStack ignores names it does not recognize. An empty list removes all permissions from the role. The Admin role always keeps its five core permissions.

```text
Create a role called Support trainees. Let its members view all books.
```

```text
Let Support trainees view all pages too. Keep all their other permissions.
```

Changes take effect immediately for every member, including you.
If no role of your account gives **Manage roles & role permissions** after a change, BookStack refuses your next request to manage roles.

```text
Delete the Support trainees role.
```

BookStack removes the role from all its members and deletes the permissions set for that role on individual items.
You cannot delete Admin, Public, or the default role for new accounts.
