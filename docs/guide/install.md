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
The default settings have empty `client_metadata_origins`, `native_client_ids`, and `clients` lists.
Configure at least one approved client before you attempt OAuth.

- For a Client ID Metadata Document (CIMD), add the provider's approved HTTPS origin to `client_metadata_origins`.
  Use the origin only, with the port if required.
  The origin must use a certificate that the BookStack host trusts.
  It must return HTTP 200 without redirects or a `Content-Encoding` header.
  The document limit is 5,120 bytes. The module stops reading the body five seconds after it sends the request.
- For a preregistered public client, add an entry to `clients` with `client_id`, `client_name`, and `redirect_uris`.
  Use the callback supplied by the approved client.
  See [MCP client registration](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/client-registration).
- For a native client, add its exact `client_id` to `native_client_ids`, with the same case.
  A native client runs on the user's device and receives the OAuth response on a loopback port, as a CLI client does.
  The entry can be the `client_id` of a preregistered client or the URL of a client metadata document.
  The client metadata cannot make a client native.

Each redirect URI must use HTTPS and match exactly.
Only a client in `native_client_ids` can also use plain HTTP on `127.0.0.1`, `[::1]`, or `localhost`.
Its HTTP loopback callback can use a different port. The scheme, host, path, and query must match character for character.
A redirect URI must not contain a control character.
The module refuses settings and client metadata with another redirect URI.

Dynamic client registration is unavailable. Restart long-running application workers after you change settings.
The module logs the reason it refuses client metadata.

Give users the full MCP URL. Append `/mcp` to the canonical BookStack URL.
The OAuth issuer uses the canonical BookStack URL.

## Upgrade the module

1. Back up BookStack and `storage/bookstack-full-mcp`.
2. Install the new ZIP with `php artisan bookstack:install-module`, as in [Install the ZIP and initialize the module](#install-the-zip-and-initialize-the-module).
3. In `storage/bookstack-full-mcp/settings.json`, find each redirect URI that starts with `http://`.
   - If the client is a native client and the host is `127.0.0.1`, `[::1]`, or `localhost`, add its exact `client_id` to `native_client_ids`.
   - Otherwise, replace the URI with the HTTPS callback supplied by the client.
4. If a native client uses a client metadata document with a plain HTTP loopback redirect URI, add the URL of the document to `native_client_ids`.
   Until you add it, the module refuses the client at sign-in and logs `redirect_uris` as the reason.
5. Run the install step again:

```sh
php artisan bookstack-full-mcp:install
```

If the step names a client and its `redirect_uris`, correct that client and run the step again.
Regenerate the route cache if you use one.

The install step revokes the refresh tokens and access tokens that the module issued before it recorded each consent.
It prints the number of refresh tokens that it revokes.
The users of these clients must sign in and approve access again, once.
Access approved after the upgrade is not affected. A second run revokes nothing.

## Make the test instance reachable

For direct CLI clients and Codex desktop in local mode, the client host must reach the MCP URL.
For the remote Claude connector and Codex Cloud, use a test instance with stable DNS, valid TLS, and HTTPS on port 443.
The hosted service needs access to MCP and OAuth service routes.
The browser needs access to BookStack sign-in and consent.
Keep the database and BookStack administration interface private.
See [Claude remote connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
and [OpenAI endpoint requirements](https://developers.openai.com/plugins/deploy/connect-chatgpt#prepare-the-endpoint).
