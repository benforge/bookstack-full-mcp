# BookStack Full MCP

[![Test coverage](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/coverage.svg)](CONTRIBUTING.md#http-checks-of-the-installed-module)
[![Security mutation score](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/security.svg)](CONTRIBUTING.md#mutation-tests-of-oauth-and-the-rights)
[![Mutation score](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/mutation.svg)](CONTRIBUTING.md#mutation-tests-of-oauth-and-the-rights)
[![BookStack API](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/routes.svg)](docs/routes.md)
[![Official MCP tests](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/mcp.svg)](docs/conformance.md)
[![PHPStan](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/phpstan.svg)](CONTRIBUTING.md#checks)
[![Code quality](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/quality.svg)](CONTRIBUTING.md#checks)
[![Code simplicity](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/simplicity.svg)](CONTRIBUTING.md#checks)
[![Architecture](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/architecture.svg)](CONTRIBUTING.md#checks)
[![Code style](https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges/style.svg)](CONTRIBUTING.md#checks)

BookStack Full MCP is a BookStack module that lets an AI client read, search, change, export, and import BookStack pages, chapters, and books, read the audit log, the instance details, and the BookStack API documentation, and manage shelves, comments, attachments, images, page history, the recycle bin, content permissions, accounts, and roles.
The client connects through the Model Context Protocol (MCP).
Each call uses the BookStack account of the person who signs in, with the permissions of that account.
The BookStack administrator can [turn off the tool families](docs/guide/install.md#turn-off-tool-families) that the users do not need.

BookStack Full MCP is an independent, unofficial project. It is not affiliated with the [BookStack project](https://codeberg.org/bookstack/bookstack). For help with this module, [report a problem](docs/guide/index.md#report-a-problem) to this project, not to the BookStack project.

## Quick start

1. [Install the module](docs/guide/install.md) on the BookStack server.
2. [Connect your client](docs/guide/connect.md) and sign in with your BookStack account.
3. Ask the client to find, read, or change a page. See [use BookStack from your client](docs/guide/use.md).

## Documentation

- [User guide](docs/guide/index.md)
- [REST routes, MCP tools and permissions](docs/routes.md)
- [Contributing](CONTRIBUTING.md)
- [Release notes](CHANGELOG.md)
- [Security policy](SECURITY.md)

## How this project is made

AI coding agents write the code, the tests, and the documentation of this project. They use Claude and Codex models. An agent that uses the other model reviews each change. Each change must pass the full test harness and the CI before it goes into `main`. The maintainer decides the scope and approves each release.

## License

GNU Affero General Public License, version 3 only. See [LICENSE](LICENSE).

BookStack® is a registered trade mark of Daniel Brown.
