# BookStack Full MCP

BookStack Full MCP is a BookStack module that lets an AI client read, search, change, and export BookStack pages.
The client connects through the Model Context Protocol (MCP).
Each call uses the BookStack account of the person who signs in, with the permissions of that account.

## Quick start

1. [Install the module](docs/guide/install.md) on the BookStack server.
2. [Connect your client](docs/guide/connect.md) to `BOOKSTACK_URL/mcp` and sign in with your BookStack account.
3. Ask the client to find, read, or change a page. See [work with pages](docs/guide/pages.md).

`BOOKSTACK_URL` is the address of your BookStack site, for example `https://bookstack.example.com`.

## Documentation

- [User guide](docs/guide/index.md)
- [Contributing](CONTRIBUTING.md)
- [Release notes](CHANGELOG.md)
- [Security policy](SECURITY.md)

## License

GNU Affero General Public License, version 3 only. See [LICENSE](LICENSE).
