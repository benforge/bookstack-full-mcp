# Install and configure the module

## Prepare BookStack

1. Set up a clean BookStack v26.12.1 test instance. Use a PHP web server, PHP 8.3 or later, and MySQL 8.0 or MariaDB 10.6 or later. A manual installation needs Composer 2.2 or later. Check the upstream list of PHP extensions. See [BookStack installation](https://www.bookstackapp.com/docs/admin/installation/#requirements).
2. Set the web root to the BookStack `public` directory. Set `APP_URL` to the canonical HTTPS URL, including any BookStack path.
3. Sign in as a BookStack administrator. Change the initial administrator credentials if your installation uses them.
4. Save a backup of the BookStack files and database. See [BookStack backup and restore](https://www.bookstackapp.com/docs/admin/backup-restore/).

## Install the ZIP and initialize the module

Get the module ZIP for your test from the person who supplies the build.
Run these commands from the BookStack installation directory.
Replace the sample path with the path to your ZIP.

```sh
php artisan bookstack:install-module /path/to/module.zip
php artisan bookstack-full-mcp:install
```

Confirm the installation of the local ZIP. If BookStack prompts for a theme, follow its setup prompt.
See [BookStack module installation](https://www.bookstackapp.com/docs/admin/commands/#install-theme-system-module)
and [theme folder setup](https://www.bookstackapp.com/hacks/applying/#theme-folder-setup).

The second command creates the data folder, default settings, encryption key, and database tables.
Run it again after you replace the module. It keeps existing data and creates missing items.
Keep `storage/bookstack-full-mcp/settings.json` and `storage/bookstack-full-mcp/encryption.key` private.
Include the directory in backups. BookStack can replace the module directory during an upgrade.

If you use a route cache, regenerate it with `php artisan route:cache` after installation.
Check that you can still sign in to BookStack.

## Configure OAuth client registration

Edit `storage/bookstack-full-mcp/settings.json` as the BookStack host administrator.
The default settings have empty `client_metadata_origins` and `clients` lists.
Configure at least one approved client before you attempt OAuth.

- For a Client ID Metadata Document (CIMD), add the provider's approved HTTPS origin to `client_metadata_origins`.
  Use the origin only, with the port if required.
  The origin must use a certificate that the BookStack host trusts.
  It must return HTTP 200 without redirects or a `Content-Encoding` header.
  The document limit is 5,120 bytes. The module stops reading the body five seconds after it sends the request.
- For a preregistered public client, add an entry to `clients` with `client_id`, `client_name`, and `redirect_uris`.
  Use the callback supplied by the approved client.
  Each redirect URI must use HTTPS. Plain HTTP is allowed only on `127.0.0.1`, `[::1]`, or `localhost`.
  The module refuses settings and client metadata with another redirect URI.
  An HTTP loopback callback can use a different port. The host, path, and query must match.
  See [MCP client registration](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/client-registration).

Dynamic client registration is unavailable. Restart long-running application workers after you change settings.
The module logs the reason it refuses client metadata.

Give users the full MCP URL. Append `/mcp` to the canonical BookStack URL.
The OAuth issuer uses the canonical BookStack URL.

## Make the test instance reachable

For direct CLI clients and Codex desktop in local mode, the client host must reach the MCP URL.
For the remote Claude connector and Codex Cloud, use a test instance with stable DNS, valid TLS, and HTTPS on port 443.
The hosted service needs access to MCP and OAuth service routes.
The browser needs access to BookStack sign-in and consent.
Keep the database and BookStack administration interface private.
See [Claude remote connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
and [OpenAI endpoint requirements](https://developers.openai.com/plugins/deploy/connect-chatgpt#prepare-the-endpoint).
