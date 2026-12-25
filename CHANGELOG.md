# Changelog

## Unreleased · 0.1

- Add BookStack OAuth sign-in, client metadata and preregistered public clients, and separate read and write consent.
- Revoke an authorization when its client presents a replaced refresh token again. The client must ask for consent again.
- Revoke at the install step the refresh tokens and access tokens issued before the module recorded each consent. Their clients must ask for consent again, once.
- Accept only HTTPS redirect URIs. Accept plain HTTP redirect URIs on a loopback host only for the clients listed in `native_client_ids`. Only their port can change. Refuse redirect URIs with a control character.
- Add MCP page listing, page reading, and search with the current BookStack account permissions.
- Add page creation in existing books and chapters, in-place updates, and deletion to the BookStack recycle bin.
- Add HTML, plain text, and Markdown page exports as text, and PDF and ZIP page exports as a link to the native BookStack export, with a 1 MiB export limit.
- Provide a BookStack theme module and a repeatable command to set up module data.
- Exercise MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18 in the installed-module HTTP tests.
- Test BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5, with and without the route cache.
