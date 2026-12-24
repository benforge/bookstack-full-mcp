# BookStack Full MCP

BookStack Full MCP is a theme module that lets MCP clients work with BookStack pages.
Each tool uses the identity and current permissions of the BookStack user who signs in through OAuth.

Version 0.1 is in development and has no published release. It covers 11 operations for page reads, search, page writes, and page exports.

- [User guide](docs/guide/index.md)
- [Contributing](CONTRIBUTING.md)
- [Changelog](CHANGELOG.md)
- [Security policy](SECURITY.md)

## Tested server compatibility

The installed-module HTTP suite passes on BookStack v26.12.1 with PHP 8.3, 8.4, and 8.5.
It runs with and without the BookStack route cache.
The tests exercise the MCP profiles 2026-07-28, 2025-11-25, and 2025-06-18.

## Client status

- **End-to-end verification pending for 0.1**: Claude Code CLI, Codex CLI, Codex desktop in local mode.
- **Untested and deferred for 0.1**: Claude Desktop, Claude web, Codex Cloud.

The CLI checks covered command syntax only. See the [connection procedures](docs/guide/connect.md) for details.

## License

GNU Affero General Public License version 3 only (`AGPL-3.0-only`). See [LICENSE](LICENSE).
