# BookStack Full MCP

BookStack Full MCP is a theme module that lets MCP clients work with BookStack pages.
Each tool uses the identity and current permissions of the BookStack user who signs in through OAuth.

Version 0.1 is in development and has no published release. It covers 11 operations for page reads, search, page writes, and page exports.

- [User guide](docs/guide/index.md)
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

### Module dependencies

The `require` section of `composer.json` lists the production dependencies of the module.
The BookStack host provides some of them, such as `laravel/framework` and `guzzlehttp/guzzle`.
`scripts/build-module.php` builds the module folder for one BookStack host.
Its vendor folder holds only the packages that the host does not provide, resolved for PHP 8.3.
The lock file of the host does not change.
The development tools in `require-dev` are never part of the module.

### HTTP checks

The HTTP checks in `tests/Http` run against a disposable BookStack v26.12.1 instance.
They are not part of `composer check`.
Install BookStack v26.12.1 with `composer install --no-dev` first.
Set `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for a test schema.
The setup script drops and creates only the tables with its table prefix (`bsfm_http_` by default).

```sh
HTTP_TEST_BOOKSTACK=/path/to/bookstack tests/Http/bin/setup.sh
vendor/bin/pest -c phpunit.http.xml
```

Set `HTTP_TEST_ROUTE_CACHE=1` to run the same checks with the BookStack route cache.
`tests/Http/bin/setup.sh --without-module` builds the instance without the module: all checks must then fail.
Run the setup again before each full run, because some checks remove rights from a test role.

`tests/Http/bin/run-installed.sh 0` runs the setup and the checks in a new private folder, without the route cache.
`tests/Http/bin/run-installed.sh 1` does the same with the route cache.
The script makes its folder in `HTTP_TEST_WORK` (default `TMPDIR`).
`HTTP_TEST_PEST_PHP` sets the PHP binary of Pest.
When the script stops, also after a failure or a signal, it stops the processes of its run, waits until they are gone and removes the folder.
The processes of the run are the processes that have `BSFM_HTTP_RUN` in their environment. The script sets this variable for each step.
Other processes stay, also if they name the folder.
Its exit code is not 0 if the setup or a check fails.

`tests/Http/bin/run-installed.sh 0 -- <command>` runs the command instead of Pest, on the ready instance.

The `BookStack host` workflow runs both modes on PHP 8.3, 8.4 and 8.5 for each pull request and each push to `main`.
Pest runs on PHP 8.5. BookStack and the module run on the PHP version of the job.

### MCP conformance

The `MCP conformance` workflow runs the official MCP conformance suite against the installed module,
in one job for each profile: 2026-07-28, 2025-11-25 and 2025-06-18.
See [MCP conformance](docs/conformance.md).

## License

GNU Affero General Public License version 3 only (`AGPL-3.0-only`). See [LICENSE](LICENSE).
