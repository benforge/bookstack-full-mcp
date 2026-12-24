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
   It keeps the items that exist.
4. If you use the BookStack route cache, make it again:

   ```sh
   php artisan route:cache
   ```

Keep `storage/bookstack-full-mcp` private and include it in your backups.

## Upgrade the module

Do the steps of [install the ZIP](#install-the-zip) with the new ZIP.
When BookStack finds the installed module, choose **Replace existing module**.
The module keeps its settings, its key, and its data.

## Allow a client

The module accepts only the clients that you allow in `storage/bookstack-full-mcp/settings.json`.

```json
{
    "client_metadata_origins": ["CLIENT_METADATA_ORIGIN"],
    "clients": [
        {
            "client_id": "CLIENT_ID",
            "client_name": "CLIENT_NAME",
            "redirect_uris": ["REDIRECT_URI"]
        }
    ]
}
```

- `CLIENT_METADATA_ORIGIN` is the HTTPS origin of a client that publishes its OAuth client metadata document, for example `https://claude.ai`.
  Use the origin only, without a path.
- `CLIENT_ID`, `CLIENT_NAME`, and `REDIRECT_URI` describe a client that has no metadata document.
  Get the client ID and the callback URL from the client documentation.
  For a callback on `http://localhost` or `http://127.0.0.1`, the port can change. The host, the path, and the query must match.

Keep only the lists that you need. Restart the PHP workers after you change the file.

Give your users the MCP URL: `BOOKSTACK_URL/mcp`. `BOOKSTACK_URL` is the value of `APP_URL`.

## Allow a hosted client

A hosted client, such as Claude on the web or ChatGPT, connects from the servers of its provider.
For this client, the MCP URL must be reachable from the internet, with a valid HTTPS certificate on port 443.
Keep the database and the BookStack administration pages private.
See [Claude remote connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
and [ChatGPT endpoint requirements](https://developers.openai.com/plugins/deploy/connect-chatgpt#prepare-the-endpoint).
