# Connect a client

Use this page to connect an MCP client to BookStack with your BookStack account.

## Before you start

- Get the MCP URL from your BookStack administrator: `BOOKSTACK_URL/mcp`.
- Make sure that your BookStack role has the **Access system API** permission.
- Make sure that the administrator [allowed your client](install.md#allow-a-client).

## Add the server

### Claude Code

1. Add the server:

   ```sh
   claude mcp add --transport http bookstack BOOKSTACK_URL/mcp
   ```

   If the administrator gave you a client ID, add `--client-id CLIENT_ID` before `bookstack`.
   You do not need `--callback-port`. Claude Code receives the sign-in response on a plain HTTP loopback callback.
   For a [native client](install.md#allow-a-client), the module accepts any port on a plain HTTP loopback callback.
   An HTTPS callback must match exactly, with the same port.
2. Start the sign-in:

   ```sh
   claude mcp login bookstack
   ```

   Claude Code asks for `mcp:read` and `mcp:write`. [Sign in](#sign-in).
3. Start Claude Code with `claude` and [ask for a page](use.md#find-and-read).

See [Claude Code MCP](https://code.claude.com/docs/en/mcp).

### Codex CLI

1. Add the server:

   ```sh
   codex mcp add bookstack --url BOOKSTACK_URL/mcp
   ```

   Codex adds the server, then starts the sign-in and asks for `mcp:read` and `mcp:write`. [Sign in](#sign-in).
   - To give read and write access, select **Approve**.
   - To give read access only, select **Deny**. Codex asks again. Select **Deny** again.
     Codex shows `access_denied` and keeps the server. Then do the next step.
2. For read access only, start the sign-in again:

   ```sh
   codex mcp login bookstack --scopes mcp:read
   ```

   [Sign in](#sign-in) and select **Approve**.
3. Start Codex with `codex` and [ask for a page](use.md#find-and-read).

See [Codex MCP](https://learn.chatgpt.com/docs/extend/mcp?surface=cli).

### Other clients

Add a custom MCP server or connector with the MCP URL and OAuth sign-in. See the documentation of your client:

- [Claude Desktop and Claude on the web](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
- [Codex in the ChatGPT desktop app](https://learn.chatgpt.com/docs/extend/mcp?surface=desktop#configure-in-the-chatgpt-desktop-app)
- [ChatGPT](https://developers.openai.com/api/docs/guides/custom-mcp-server)

## Sign in

The client opens the BookStack sign-in page in your browser.

1. Check the BookStack address, then sign in.
2. On the consent page, check the account, the client name, and the access that the client asks for:
   - `mcp:read` lets the client list and read pages, chapters, books, shelves, attachments, images, comments, revisions, and imports, compare revisions, export pages, chapters, and books, search content, list tags and recycle bin items, and read content permissions, system details, API documentation, and your account name.
   - `mcp:write` also lets the client create, change, and delete pages, chapters, books, shelves, attachments, images, and comments, restore and delete revisions, upload, run, and delete imports, and move pages, chapters, and attachments. It can also restore or permanently purge recycle bin items, list roles and accounts to choose, and change content permissions and ownership. The list and the change depend on the BookStack permissions of your account. See [the permissions that they need](use.md#read-and-change-content-permissions). Restoring a revision replaces the page name and content. Deleting a revision is permanent. The client can change the owner and remove access to a book and its contents. See [what a deletion removes](use.md#delete), [how to use the recycle bin](use.md#use-the-recycle-bin), and [how to import content](use.md#import-content-from-a-zip-file).
   - `mcp:admin` lets the client [read audit log entries](use.md#read-the-audit-log), including IP addresses, and [list, read, create, update, and delete accounts](use.md#manage-accounts), with email addresses. The same consent covers reading roles, and creating, changing, or deleting roles. It covers immediate changes to role and account permissions, including your own. BookStack permanently deletes an account that you delete.
3. Select **Approve** to give this access, or **Deny** to refuse it.

## Give write access

When you ask for a content change without write access, the module refuses the call and asks the client for the first access that is missing: read access first, then `mcp:write`. A tool that the instance turned off can get another answer. See [Turn off tool families](install.md#turn-off-tool-families).
If your client supports this request, it opens the consent page again. Approve the new access only if you want the client to create, change, move, import, delete, restore, or permanently purge content, or to change content permissions or owners.

With Codex CLI, sign in again for read and write access. To keep administrative access, use [all three scopes](#give-administrative-access).

```sh
codex mcp login bookstack --scopes mcp:read,mcp:write
```

## Give administrative access

At the first sign-in, the module suggests only `mcp:read` and `mcp:write`. See what they let the client do in step 2 of [Sign in](#sign-in).
If you ask to read the audit log, [manage accounts](use.md#manage-accounts), or [manage roles](use.md#manage-roles) without administrative access, the module asks the client to add the first access that is missing to your existing access: read access first, then `mcp:admin`. A tool that the instance turned off can get another answer. See [Turn off tool families](install.md#turn-off-tool-families).
If your client supports this request, it opens the consent page again.
Check the full list of permissions before you approve.

With Codex CLI, sign in again for read and administrative access.

```sh
codex mcp login bookstack --scopes mcp:read,mcp:admin
```

To include write access to content, use all three scopes.

```sh
codex mcp login bookstack --scopes mcp:read,mcp:write,mcp:admin
```

## Stop access

To remove the saved connection from this device, sign out in the client. The authorization in BookStack stays active.

```sh [Claude Code]
claude mcp logout bookstack
```

```sh [Codex CLI]
codex mcp logout bookstack
```

For other clients, disconnect the connector or the server in the client settings.

Ask the BookStack administrator to remove **Access system API** from every role on your account to suspend MCP access. This also suspends MCP access for other accounts that get this permission only from these roles. Unexpired authorizations work again when the administrator restores the permission.

To end access for one client or all clients of the account, ask the BookStack administrator to [revoke the authorizations](install.md#revoke-authorizations). A client with a revoked authorization needs fresh consent to connect again.
