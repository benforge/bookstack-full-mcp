# Install the module

Use this page to install the module on a BookStack server and to allow the MCP clients of your users.
You need shell access to the BookStack server.

## Before you start

The module uses PHP libraries that BookStack installs.
Keep BookStack up to date. See [Updating BookStack](https://www.bookstackapp.com/docs/admin/updates/).

- Use a BookStack and PHP version that the [release notes](../../CHANGELOG.md) list.
- Make a backup of the BookStack files and database. See [BookStack backup and restore](https://www.bookstackapp.com/docs/admin/backup-restore/).
- Set `APP_URL` in the BookStack `.env` file to the HTTPS address that users open.
  The module refuses a plain HTTP `APP_URL`, except on `localhost`, `127.0.0.1`, and `[::1]`: in plain HTTP, the codes and the tokens travel in clear text.

## Install the ZIP

1. Download the module ZIP from the [releases page](https://github.com/benforge/bookstack-full-mcp/releases).
2. In the BookStack folder, install the ZIP:

   ```sh
   php artisan bookstack:install-module MODULE_ZIP
   ```

   `MODULE_ZIP` is the path of the ZIP file.
   Answer `yes` to confirm the installation.
   If BookStack has no theme folder, answer `yes` to create one.
   See [BookStack module installation](https://www.bookstackapp.com/docs/admin/commands/#install-theme-system-module).
3. If the installer created a theme folder, enable this theme. Add this line to the BookStack `.env` file:

   ```text
   APP_THEME=THEME_FOLDER
   ```

   `THEME_FOLDER` is the name that the installer shows in its message `You will need to set APP_THEME=THEME_FOLDER in your BookStack env configuration to enable this theme!`.
4. Create the module data:

   ```sh
   php artisan bookstack-full-mcp:install
   ```

   The command creates the `storage/bookstack-full-mcp` folder, the settings, an encryption key, and the database tables.
   If `APP_URL` uses plain HTTP on another host, the command stops with the message `APP_URL must use HTTPS` and creates nothing.
   Correct `APP_URL` in the BookStack `.env` file, then run the command again.
5. If you use the BookStack route cache, make it again:

   ```sh
   php artisan route:cache
   ```

Keep `storage/bookstack-full-mcp` private and include it in your backups.

## Upgrade the module

1. Make a backup of BookStack and of `storage/bookstack-full-mcp`.
2. In the BookStack folder, install the new ZIP:

   ```sh
   php artisan bookstack:install-module MODULE_ZIP
   ```

   When BookStack finds the installed module, choose **Replace existing module**.
3. Run the install step again:

   ```sh
   php artisan bookstack-full-mcp:install
   ```

   If the step names a client and its `redirect_uris`, correct that client and run the step again.
4. If you use the BookStack route cache, make it again:

   ```sh
   php artisan route:cache
   ```

The module keeps its settings, its key, and its data.

## Allow a client

The module accepts only the clients that you allow in `storage/bookstack-full-mcp/settings.json`.

```json
{
    "client_metadata_origins": ["CLIENT_METADATA_ORIGIN"],
    "native_client_ids": ["NATIVE_CLIENT_ID"],
    "clients": [
        {
            "client_id": "CLIENT_ID",
            "client_name": "CLIENT_NAME",
            "redirect_uris": ["REDIRECT_URI"]
        }
    ]
}
```

- `CLIENT_METADATA_ORIGIN` is the HTTPS origin of a client that publishes its OAuth client metadata document.
  The `client_id` of this client is the URL of its document.
  The origin is the HTTPS scheme, the host, and the port if the URL has one, without the path.
  For example, the origin of `https://client.example.test:8443/client.json` is `https://client.example.test:8443`.
  The BookStack server must trust the certificate of this origin.
  The document URL must return HTTP 200 directly, without a redirect and without a `Content-Encoding` header.
  The response must give its size in a `Content-Length` header or use the chunked transfer coding, so that the module can check that the document is complete.
  The module refuses a response without them, and a response that ends before the end that they give.
  The document limit is 5,120 bytes. The module refuses the client when the request takes more than five seconds, from the start of the connection to the end of the document.
  These five seconds include the name resolution only when the PHP `curl` extension of BookStack uses an asynchronous resolver. To check it, run this command with the PHP of BookStack:

  ```sh
  php --ri curl
  ```

  The output must contain the line `AsynchDNS => Yes`.
  The module keeps a valid document in the BookStack cache for five minutes. A change to the document applies after at most five minutes.
- `NATIVE_CLIENT_ID` is the exact `client_id` of a native client, with the same case.
  A native client runs on the user's device and receives the OAuth response on a loopback port, as a CLI client does.
  The entry can be the `client_id` of a preregistered client or the URL of a client metadata document.
  The client metadata cannot make a client native.
- `CLIENT_ID`, `CLIENT_NAME`, and `REDIRECT_URI` describe a client that has no metadata document.
  Get the client ID and the callback URL from the client documentation.

Claude Code and Codex CLI are native clients with a client metadata document. To allow them, use these values:

| Client | `client_metadata_origins` | `native_client_ids` |
| --- | --- | --- |
| Claude Code | `https://claude.ai` | `https://claude.ai/oauth/claude-code-client-metadata` |
| Codex CLI | `https://chatgpt.com` | `https://chatgpt.com/oauth/codex/client.json` |

For another client, get its `client_id` from the client documentation.
When the module refuses a client, it writes the reason in the BookStack log at the `info` level, with the origin and the path of the `client_id`.
When the `client_id` is not a URL, the log entry has no origin and no path.

Each redirect URI must use HTTPS and match exactly.
Only a client in `native_client_ids` can also use plain HTTP on `127.0.0.1`, `[::1]`, or `localhost`.
On these hosts, the port of its plain HTTP redirect URI can change.
The scheme, the host, the path, and the query must match character for character.
A redirect URI must not contain a control character.
The module refuses settings and client metadata with another redirect URI.

Keep only the lists that you need. Restart the PHP workers after you change the file.

Give your users the MCP URL: `BOOKSTACK_URL/mcp`. `BOOKSTACK_URL` is the value of `APP_URL`.

## Turn off tool families

Turn off the tools that your users do not need. No client then sees these tools, and no client can call them.

Add `disabled_tool_families` to `storage/bookstack-full-mcp/settings.json`. This example turns off the tools for accounts, every tool that creates, changes, or deletes content, and the tool that lists the roles and accounts to choose for content permissions.
The tool that reads the name and ID of the signed-in account stays on.

```json
{
    "disabled_tool_families": ["users", "write"]
}
```

The list holds family names. A tool is off when it belongs to at least one family in the list.
Use these names:

| Family | Turns off |
| --- | --- |
| `attachments` | The tools for attachments |
| `audit-log` | The tool for the audit log |
| `books` | The tools for books, and the book exports |
| `chapters` | The tools for chapters, and the chapter exports |
| `comments` | The tools for comments |
| `content-permissions` | The tools for the permissions of content, and the tool that lists the roles and accounts to choose for them |
| `docs.json` | The tool for the BookStack API documentation |
| `image-gallery` | The tools for images |
| `imports` | The tools for imports |
| `my-account` | The tool that reads the name and ID of the signed-in account |
| `pages` | The tools for pages, and the page exports |
| `recycle-bin` | The tools for the recycle bin |
| `revisions` | The tools for page revisions |
| `roles` | The tools for roles. It does not turn off the tool that lists the roles and accounts to choose for content permissions (`content-permissions`), or the tool that reads the name and ID of the signed-in account (`my-account`). |
| `search` | The tools for search |
| `shelves` | The tools for shelves |
| `system` | The tool for the BookStack version and the instance details |
| `tags` | The tools for tag names and tag values |
| `users` | The tools for accounts. It does not turn off the tool that lists the roles and accounts to choose for content permissions (`content-permissions`), or the tool that reads the name and ID of the signed-in account (`my-account`). |
| `write` | Every tool that creates, changes, or deletes content, and the tool that lists the roles and accounts to choose for content permissions. The tools for accounts and roles are in `admin`, not in `write`. |
| `admin` | Every tool for accounts and roles, and the tool for the audit log. It does not turn off the tool that lists the roles and accounts to choose for content permissions (`content-permissions`), or the tool that reads the name and ID of the signed-in account (`my-account`). |

Restart the PHP workers after you change the file.

- A client that lists the tools does not see a tool that is off. Every other tool stays in the list with the same description.
- A client that sends one call to a tool that is off, as one JSON object and not in a list, gets an error that names the tool and says that this instance turned it off. The client gets it whatever access the user granted to it. The checks of the sign-in and of the BookStack account come first, and other checks of the protocol can answer before this error. The module sends no request to BookStack for this tool, and the BookStack data stays as it was.
- A batch is a list of messages, even when the list holds only one call. The module checks the access of a batch like the access of any other request, as the next point says. The server then runs no call of a batch, and a batch never gets the error that names a tool that is off.
- Any other request needs read access first, then the access of each tool that is on and that the request calls.
- The consent page does not change. It describes the whole access that a client asks for, also when the instance turns off some of its tools.
- A name that is not in the table, a name that the list holds twice, an object, or any other value that is not a list of the names in the table makes the settings invalid. The module then writes `Invalid BookStack Full MCP settings` with the names that you can use.

Without `disabled_tool_families`, or with an empty list, every tool stays on. The BookStack permissions of the signed-in account and the access that the user granted still apply to every tool that stays on.

## Limit the OAuth requests

The module accepts 30 OAuth requests per minute from each client address.
This limit applies to the authorization, consent, token, and revocation requests together.
The module counts the requests in the BookStack cache, with a lock for each address, so the count stays exact when several PHP workers serve requests at the same time.
When the BookStack cache cannot save the count, the module always answers HTTP 429.
If the cache reports this failure with an error, as the default file cache does, the module also writes the error to the BookStack log.

All accounts that connect from the same address share these 30 requests per minute. For example:

- the users of a network that connects to BookStack through one NAT address;
- the users of a hosted client that connect from the same server of its provider;
- all users behind a reverse proxy that is not in the `APP_PROXIES` line below.

When these accounts send more than 30 OAuth requests in one minute together, each client that sends a request above the limit receives HTTP 429 with a `Retry-After` header.
You cannot change this limit.

If BookStack runs behind a reverse proxy, add the address of the proxy to the BookStack `.env` file:

```text
APP_PROXIES=PROXY_ADDRESS
```

`PROXY_ADDRESS` is the IP address of the proxy. Separate two or more addresses with commas.
Without this line, the module counts the requests of all clients as requests from the proxy.

## Allow a hosted client

A hosted client, such as Claude on the web or ChatGPT, connects from the servers of its provider.
For this client, the MCP URL must be reachable from the internet, with a valid HTTPS certificate on port 443.
Keep the database and the BookStack administration pages private.
See [Claude remote connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
and [ChatGPT endpoint requirements](https://developers.openai.com/plugins/deploy/connect-chatgpt#prepare-the-endpoint).

## Revoke authorizations

From the BookStack folder, run this command to revoke a client's authorizations and unused authorization codes for an account.

```sh
php artisan bookstack-full-mcp:revoke ACCOUNT --client=CLIENT_ID
```

Replace `ACCOUNT` with the BookStack email address or numeric user ID.
Replace `CLIENT_ID` with the exact OAuth client ID, including its case.
Omit `--client` to revoke the authorizations and unused codes for all clients of the account.
For example, the command can give this output:

```text
Revoked 1 authorization(s) and 2 unused authorization code(s).
```

The BookStack log records two types of warning:

- An administrator revokes an account's grants. The warning records the account ID and both counts. If the command specifies a client, it also records the client ID.
- The module revokes an active authorization because its client presents again a replaced refresh token. See [Delete expired data](#delete-expired-data). The warning records the account ID, client ID, and authorization count for the revoked authorization.

The command compares the exact value of `--client` with the client IDs of the account.
The warnings record at most the first 2,048 characters of the client ID.
For a client ID that is a URL, they record at most the first 2,048 characters of its origin and path.
The warnings omit tokens and their fingerprints.

## Remove the access of a person

Use this section when you remove a person from your identity provider only.
BookStack updates the roles of an LDAP, OIDC, or SAML account only when the person signs in. See [BookStack group sync](https://www.bookstackapp.com/docs/admin/oidc-auth/#group-sync).
An MCP client does not sign in again: while its refresh token is valid, the module renews its tokens.
Thus, the MCP access of the person stays until you do one of these actions in BookStack:

- **Delete the account.** The module deletes all the authorizations, codes, and tokens of the account. The other accounts keep theirs.
  If the module cannot delete them, BookStack deletes the account all the same, and the module writes this error with the account ID: `OAuth grants of a deleted BookStack account were not deleted.`
  The error goes to the BookStack log. If the BookStack log cannot write, the module does not record the error.
  The module refuses all MCP requests and token renewals of a deleted account.
- **Remove from the account each role that gives the Access system API permission.** The module refuses the MCP requests and the token renewals of the account.
  The authorizations stay. If the account gets this permission again, its clients can use again their tokens that have not expired and are not revoked.
  An expired or revoked token stays refused.

To [revoke the authorizations](#revoke-authorizations) of the account is not sufficient.
The command revokes the authorizations and the unused codes that exist, but the account keeps its roles.
If the person is still signed in to BookStack, a client of the person gets the consent page again, without a new sign-in, and the person can approve it.
To keep the access removed, remove each role that gives the Access system API permission, or delete the account.

## Delete expired data

The module keeps the authorization codes and the tokens after they expire.
Run this command from the BookStack folder to delete them:

```sh
php artisan bookstack-full-mcp:purge
```

The command deletes the codes and the tokens whose expiry date has passed, and the authorizations that have no refresh token left.
It keeps the codes and the tokens that have not expired, also the used and revoked ones.
Thus, the module can still detect the replay of a replaced refresh token that has not expired, and it refuses this token.
The module revokes the authorization and writes the warning only if the client of the token presents it, the account still has API access, and the authorization is active.
If another client presents the token, or if the account has no API access, the module refuses the token but does not revoke the authorization.
If the authorization is already revoked, for example after an earlier replay, the module writes no new warning.
A refresh token expires 30 days after the module issues it.
After the command deletes an expired refresh token, the module only refuses this token. It does not revoke the authorization and it writes no warning.
The command gives the number of rows that it deleted from each table. For example:

```text
deleted 2 row(s) from table full_mcp_auth_codes
deleted 5 row(s) from table full_mcp_access_tokens
deleted 1 row(s) from table full_mcp_refresh_tokens
deleted 1 row(s) from table full_mcp_authorizations
```

Run the command on a schedule. For example, to run it each day at 03:00 with cron, add this line to the crontab of the user that runs BookStack:

```text
0 3 * * * cd BOOKSTACK_FOLDER && php artisan bookstack-full-mcp:purge
```

`BOOKSTACK_FOLDER` is the path of the BookStack folder.
