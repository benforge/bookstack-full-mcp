<?php

declare(strict_types=1);

it('keeps API syntax out of the user guide', function (string $page, string $marker): void {
    $path = dirname(__DIR__, 3) . '/docs/guide/' . $page;
    expect(is_file($path))->toBeTrue("The guide page {$page} must exist.");
    expect((string) file_get_contents($path))->not->toMatch($marker);
})->with(['use.md', 'troubleshoot.md'])->with([
    'tool name' => '/\bbookstack_\w*/i',
    'JSON fence' => '/^\h*(?:`{3,}|~{3,})\h*json\b/im',
    'ID marker' => '/\b(?:ids?|\w+_id)\b/i',
    'search filter' => '/\{[a-z][\w-]*\s*:[^}]*\}/i',
    'search tag' => '/\[[^\]\n]+=[^\]\n]+\](?!\()/',
    'search operator' => '/(?:^|\s)[+-]"[^"\n]+"/m',
]);

it('shows how to read and change part of a page and handle a conflict', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect(strtolower($guide))->toContain('outline', 'inside another block', 'section', 'append', 'replace', 'exactly once', 'read the page again', 'markdown source', 'plain text');
});

it('shows how to work with comments and warns about permanent deletion', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*comment/im')
        ->toMatch('/reply to .*comment/i')
        ->toMatch('/archive .*comment/i')
        ->toMatch('/permanently deletes comments/i');
});

it('explains gallery images, drawings, the transfer limit and permanent deletion', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*image/im')
        ->toContain('draw.io')
        ->toMatch('/image.{0,80}1,048,576 bytes/i')
        ->toMatch('/permanently deletes the image/i');
});

it('explains which image URLs work and shows how to read one before adding a drawing', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $images = explode('## Export', explode('## Use images and drawings', $guide)[1])[0];
    $images = strtolower($images);
    expect($images)->not->toContain('logo');
    expect($images)->toContain('page', 'book', 'shelf', 'cover', 'avatar')
        ->toMatch('/show .*https:\/\/.*\/uploads\/images\//')
        ->toMatch('/[^\n]+\.\n\n```text\nadd network/');
});

it('shows how to set a cover image and add images to a page, with their limits', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*image/im')
        ->toMatch('/cover image of the .* book/i')
        ->toMatch('/remove the cover image/i')
        ->toMatch('/cannot send a cover image above one of two limits: the limit of the module, 1,048,576 bytes, and the upload limit of BookStack/i')
        ->toMatch('/these are the limits of \[attached files\]\(#attach-files-and-links\)/i')
        ->toMatch('/the module also refuses an image that BookStack cannot read/i')
        ->toMatch('/the book or shelf keeps its current cover/i')
        ->toMatch('/permission to create images/i')
        ->toMatch('/removes an image above its upload limit/i');
    expect($guide)->not->toMatch('/BookStack refuses a larger file/i');
});

it('shows how to list, compare, restore and delete page revisions, with the BookStack rights of each action', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toContain("\n## Review the history of a page\n");
    $history = explode("\n## ", explode("\n## Review the history of a page\n", $guide)[1] ?? '')[0];
    expect($history)->toMatch('/list the revisions of/i')
        ->toMatch('/what changed in .*revision/i')
        ->toMatch('/restore .*revision/i')
        ->toMatch('/delete .*revision/i')
        ->toContain('the **View** permission for **Revisions**', 'permission to view the page', 'permission to edit the page', 'permission to delete the page')
        ->toMatch('/adds a new revision/i')
        ->toMatch('/permanently deletes the revision/i')
        ->toMatch('/current revision/i');
    expect($guide)->toContain('(#review-the-history-of-a-page)');
});

it('shows how to upload, check, run and delete a ZIP import, with the BookStack rights and the size limits', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toContain("\n## Import content from a ZIP file\n");
    $import = explode("\n## ", explode("\n## Import content from a ZIP file\n", $guide)[1] ?? '')[0];
    expect($import)->toContain('**Portable ZIP**', '**Import content**', 'permission to create', '1,048,576 bytes', 'upload limit of BookStack')
        ->toMatch('/upload .*ZIP file/i')
        ->toMatch('/list .*imports/i')
        ->toMatch('/run the import/i')
        ->toMatch('/removes the import/i')
        ->toMatch('/delete .*import/i')
        ->toMatch('/permanently deletes the import/i');
    expect($guide)->toContain('(#import-content-from-a-zip-file)');
});

it('lists the rights to run an import for each kind of content that the ZIP file holds', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $import = explode("\n## ", explode("\n## Import content from a ZIP file\n", $guide)[1] ?? '')[0];
    expect($import)->toMatch('/\*\*Create\*\* for \*\*Books\*\*, \*\*Chapters\*\*, \*\*Pages\*\*, \*\*Images\*\* and \*\*Attachments\*\*/')
        ->toMatch('/book[^\n]*permission to create books\. if the book has chapters, you also need \*\*All\*\* for \*\*Create\*\* on \*\*Chapters\*\*\. if it has pages, directly or in its chapters, you also need \*\*Own\*\* or \*\*All\*\* for \*\*Create\*\* on \*\*Pages\*\*/i')
        ->toMatch('/chapter[^\n]*permission to create chapters in the book that you choose[^\n]*if the chapter has pages[^\n]*permission to create pages in that book/i')
        ->toMatch('/page[^\n]*permission to create pages in the book or chapter that you choose/i')
        ->toMatch('/if a page in the ZIP file has images[^\n]*permission to create images/i')
        ->toMatch('/if a page in the ZIP file has attachments[^\n]*permission to create attachments/i');
});

it('promises an unchanged state only after a refused import run, and keeps the BookStack upload limit for a large ZIP', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $import = explode("\n## ", explode("\n## Import content from a ZIP file\n", $guide)[1] ?? '')[0];
    expect($import)->not->toMatch('/fails[^.]*adds nothing/i');
    expect($import)->not->toMatch('/for a larger ZIP file, open/i');
    expect($import)->toMatch('/refuses the run because of the parent [^.]*or your permissions, it adds nothing and keeps the import\./i')
        ->toMatch('/check the content and your pending imports before you/i')
        ->toMatch('/ZIP file above 1,048,576 bytes that is within the upload limit of BookStack, open \*\*Books\*\*/i')
        ->toMatch('/BookStack refuses a ZIP file above its upload limit/i')
        ->toMatch('/make the ZIP file smaller[^.]*administrator/i');
});

it('names the restore and the purge in the opening sentence', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $opening = explode("\n", $guide)[2] ?? '';
    expect($opening)->toContain('restore', 'purge');
});

it('explains that a link can point to another heading with the same first words after an edit', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toContain('another heading whose title starts with the same words');
});

it('warns that appending a list item can change the spacing of the whole list', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/append an item to a list on a Markdown page, BookStack can show the whole list with more space between the items/i');
});

it('says that other accounts imports can be seen, run and deleted with the app settings right', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toContain('you also see, run, and delete the imports of other accounts');
});

it('warns that a permission change can remove your own access and explains how to remove all overrides', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $permissions = explode("\n## ", explode("\n## Read and change content permissions\n", $guide)[1] ?? '')[0];
    expect($permissions)->toContain('This includes your own access.')
        ->toContain('If you ask the client to remove all role permissions, BookStack removes the permissions that this item sets for specific roles.')
        ->toContain('The other roles follow the fallback permissions of the item. Without fallback permissions, they follow the permissions that the item inherits, then the permissions of their role.')
        ->toContain('The Admin role keeps its access.');
    expect($permissions)->not->toContain('the fallback applies to every role');
    expect($permissions)->not->toMatch('/empty list/i');
});

it('says what a restore does when the parent is in the recycle bin', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $bin = explode("\n## ", explode("\n## Use the recycle bin\n", $guide)[1] ?? '')[0];
    expect($bin)->toContain('BookStack restores nothing and removes the item from the recycle bin. The item stays deleted.')
        ->toContain('When you restore the parent, BookStack also restores the deleted items inside it.');
});

it('shows how to manage accounts, with the BookStack right, the scope and the effects of each action', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toContain("\n## Manage accounts\n");
    $accounts = explode("\n## ", explode("\n## Manage accounts\n", $guide)[1] ?? '')[0];
    expect($accounts)->toMatch('/list the accounts/i')
        ->toMatch('/create an account/i')
        ->toMatch('/delete the account/i')
        ->toContain('**Manage users**', '(`mcp:admin`)', '(connect.md#give-administrative-access)')
        ->toContain('email address')
        ->toContain('Role changes apply from the next request.')
        ->toContain('**An update can give the administrator role to any account, including your own.**')
        ->toContain('**BookStack permanently deletes the account.**')
        ->toContain('BookStack refuses to delete the last administrator, to remove its administrator role, or to delete the guest account.')
        ->toContain('BookStack does not refuse to delete your own account.')
        ->toContain('The password does not appear in a result, an error, or a log.')
        ->toContain('Check that the other account exists before you delete.')
        ->toContain('If the client names an account that does not exist, BookStack still deletes the account, and the content has no owner, as if you had not named one.')
        ->toContain('BookStack also refuses invalid data and a duplicate email address.')
        ->toContain('After each of these refusals, nothing changes.')
        ->toContain('Another error during an update can change the account.')
        ->toContain('For example, if a role does not exist, BookStack can already have removed the previous roles of the account.')
        ->toContain('It then shows an error and records nothing in the audit log.')
        ->toContain('After an error, ask the client to show the roles of the account again.')
        ->toContain('For each action that succeeds, the audit log shows your account as the author of the change.');
    expect($accounts)->not->toContain('and nothing changes.');
    expect($guide)->toContain('(#manage-accounts)');
});

it('says which request BookStack refuses after the last role with Manage users is removed', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $accounts = explode("\n## ", explode("\n## Manage accounts\n", $guide)[1] ?? '')[0];
    expect($accounts)->toContain('BookStack gives you the permissions of all your roles together.')
        ->toContain('When no role of your account gives **Manage users**, BookStack refuses the next request to manage accounts.')
        ->toContain('BookStack also refuses the next request to read the [audit log](#read-the-audit-log).')
        ->toContain('Every other request still needs **Access system API** and its own BookStack permissions.')
        ->toContain('To suspend all MCP access, see [Stop access](connect.md#stop-access).')
        ->toContain('If you remove from your own account the last role that gives you the **Manage users** permission, BookStack refuses the next request of the client to manage accounts.')
        ->toContain('If another role of your account still gives **Manage users**, your account keeps it.')
        ->toContain('If the removed role was the only one that gave **Access system API**, BookStack refuses the next request of the client, also to manage accounts. See [Stop access](connect.md#stop-access).');
    expect($accounts)->not->toContain('Other requests, for example to read content, still work.');
    expect($accounts)->not->toContain('If another role of your account still gives it, nothing changes.');
    expect($accounts)->not->toContain('If your role loses it');
    expect($accounts)->not->toContain('the client shows no account data');
    expect($accounts)->not->toContain('permission, the next request of the client is refused');
});

it('says that BookStack refuses a request to manage roles only when no role of the account gives the permission', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $roles = explode("\n## ", explode("\n## Manage roles\n", $guide)[1] ?? '')[0];
    expect($roles)->toContain('If no role of your account gives **Manage roles & role permissions** after a change, BookStack refuses your next request to manage roles.');
    expect($roles)->not->toContain('If you remove your own permission to manage roles');
});

it('says in the HTTP 429 row that accounts behind a proxy share its address only when APP_PROXIES lacks the proxy', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/troubleshoot.md');
    expect($guide)->toContain('Behind a reverse proxy that is not in the `APP_PROXIES` line, all users share the address of the proxy. See [how to list the proxy](install.md#limit-the-oauth-requests).');
    expect($guide)->not->toContain('Behind a reverse proxy, all users have the address of the proxy.');
});

it('describes the two instance reads and the details of the instance that they show', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $reads = explode("\n## ", explode("\n## Read the instance details and the API documentation\n", $guide)[1] ?? '')[0];

    expect($reads)->not->toBe('')
        ->toContain('version', 'instance identifier', 'base address', 'application name', 'logo')
        ->toContain('complete API documentation')
        ->toContain('**Access system API**')
        ->toContain('changes nothing in BookStack');
});

it('says that the client can list the roles and at most 20 accounts to choose for permissions, search an account by name, with the BookStack rights', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $permissions = explode("\n## ", explode("\n## Read and change content permissions\n", $guide)[1] ?? '')[0];

    expect($permissions)->toContain('To help you choose, the client can list the accounts that can become the owner, and the roles that you can give permissions to.')
        ->toContain('The list gives every role except Admin, and at most 20 accounts. Both are sorted by name.')
        ->toContain('To find another account, ask the client to search for a part of its name.')
        ->toContain('This list needs one of these two permissions, or **Manage users**.')
        ->toContain('The guest account cannot get this list, even with these permissions.');
    expect($permissions)->not->toContain('the accounts that you can choose as the owner or give permissions to');
});

it('keeps the role permissions and administrative access of the roles section to the management of roles', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $roles = explode("\n## ", explode("\n## Manage roles\n", $guide)[1] ?? '')[0];

    expect($roles)->toContain('To choose a role for the permissions of a shelf, book, chapter, or page, you need neither this permission nor administrative access. See [Read and change content permissions](#read-and-change-content-permissions).');
});

it('says that the client can read your account name to find your own comments', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $comments = explode("\n## ", explode("\n## Discuss a page in comments\n", $guide)[1] ?? '')[0];

    expect($comments)->toContain('To find your own comments and replies, the client can read the name of your account.');
});
