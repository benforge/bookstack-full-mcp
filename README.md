# BookStack Full MCP

Full MCP server for BookStack.

The goal is to give MCP clients access to all BookStack REST API operations, for read and write.
Each operation runs with the identity and permissions of the BookStack user who signs in through OAuth.

This project is in early development. It is not ready for use.

## Requirements

- The distributed code targets PHP 8.3 or later.
- The development tools need PHP 8.4 or later. The reference environment uses PHP 8.5 and Composer 2.9.

## Development

The development tools have their own Composer lock file.
They do not use the production dependencies of BookStack.

Run the Composer commands from the root of the repository.

```sh
composer install
composer check
```

`composer check` runs these checks:

| Script | Command |
| --- | --- |
| `test` | `pest` |
| `analyse` | `phpstan analyse` (level 10, strict rules, deprecation rules) |
| `rector` | `rector process --dry-run` |
| `deps` | `composer-dependency-analyser` |

It also runs `composer validate` and `composer audit`.

`composer insights` runs PHP Insights. It is a measure only. It has no thresholds yet.

## License

GNU Affero General Public License version 3 only (`AGPL-3.0-only`). See [LICENSE](LICENSE).
