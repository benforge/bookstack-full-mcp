# Install the module

Use this page to install the module on a BookStack server and to allow the MCP clients of your users.
You need shell access to the BookStack server.

## Before you start

- Use a BookStack and PHP version that the [release notes](../../CHANGELOG.md) list.
- Make a backup of the BookStack files and database. See [BookStack backup and restore](https://www.bookstackapp.com/docs/admin/backup-restore/).
- Set `APP_URL` in the BookStack `.env` file to the HTTPS address that users open.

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
3. Create the module data:

   ```sh
   php artisan bookstack-full-mcp:install
   ```

   The command creates the `storage/bookstack-full-mcp` folder, the settings, an encryption key, and the database tables.
4. If you use the BookStack route cache, make it again:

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
3. In `storage/bookstack-full-mcp/settings.json`, find each redirect URI that starts with `http://`.
   - If the client is a [native client](#allow-a-client) and the host is `127.0.0.1`, `[::1]`, or `localhost`, add its exact `client_id` to `native_client_ids`.
   - Otherwise, replace the URI with the HTTPS callback of the client.
4. If a native client uses a client metadata document with a plain HTTP loopback redirect URI, add the URL of the document to `native_client_ids`.
   Until you add it, the module refuses the client at sign-in and logs `redirect_uris` as the reason.
5. Run the install step again:

   ```sh
   php artisan bookstack-full-mcp:install
   ```

   If the step names a client and its `redirect_uris`, correct that client and run the step again.
6. If you use the BookStack route cache, make it again:

   ```sh
   php artisan route:cache
   ```

The module keeps its settings, its key, and its data.
The install step revokes the refresh tokens and access tokens that the module issued before it recorded each consent.
It prints the number of refresh tokens that it revokes.
The users of these clients must sign in and approve access again, once.
Access approved after the upgrade is not affected. A second run revokes nothing.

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
  The document limit is 5,120 bytes. The module stops reading the body five seconds after it sends the request.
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
When the module refuses a client, it writes the `client_id` and the reason in the BookStack log at the `info` level.

Each redirect URI must use HTTPS and match exactly.
Only a client in `native_client_ids` can also use plain HTTP on `127.0.0.1`, `[::1]`, or `localhost`.
On these hosts, the port of its plain HTTP redirect URI can change.
The scheme, the host, the path, and the query must match character for character.
A redirect URI must not contain a control character.
The module refuses settings and client metadata with another redirect URI.

Keep only the lists that you need. Restart the PHP workers after you change the file.

Give your users the MCP URL: `BOOKSTACK_URL/mcp`. `BOOKSTACK_URL` is the value of `APP_URL`.

## Allow a hosted client

A hosted client, such as Claude on the web or ChatGPT, connects from the servers of its provider.
For this client, the MCP URL must be reachable from the internet, with a valid HTTPS certificate on port 443.
Keep the database and the BookStack administration pages private.
See [Claude remote connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
and [ChatGPT endpoint requirements](https://developers.openai.com/plugins/deploy/connect-chatgpt#prepare-the-endpoint).
