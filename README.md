# BookStack Full MCP

Full MCP server for BookStack.

The goal is to give MCP clients access to all BookStack REST API operations, for read and write.
Each operation runs with the identity and permissions of the BookStack user who signs in through OAuth.

This project is in early development. It is not ready for use.

## Requirements

- The distributed code targets PHP 8.3 or later.
- The development tools need PHP 8.4 or later. The reference environment uses PHP 8.5 and Composer 2.9.

## Client ID Metadata Documents

The setting `client_metadata_origins` lists the HTTPS origins that may serve Client ID Metadata Documents.
The module gets each document with these limits:

- The certificate of the origin must be valid for the instance. The module does not follow redirects.
- The response must have the status 200.
- The module stops reading the body of the document 5 seconds after it sends the request.
- The document must be 5120 bytes or less.
- The module sends `Accept-Encoding: identity`. The origin must send the document without a content coding.
  The module refuses a response with a `Content-Encoding` header, for example `gzip` or `deflate`.
  An origin that can only send compressed documents does not work with the module.

The module logs the reason of each refused client.

## Page exports

The five `bookstack_pages_export_*` tools take a page ID. BookStack checks the account's export and page view rights on each call.
HTML, plain text, and Markdown return text. PDF and ZIP return these fields in `structuredContent`.

| Field | Value |
| --- | --- |
| `mimeType` | `application/pdf` or `application/zip` |
| `size` | Byte count before Base64 encoding |
| `sha256` | Hexadecimal SHA-256 of the file bytes |
| `base64` | File data as Base64 |

Decode `base64` and check the size and SHA-256 before you save a file.
The tools accept exports up to 1,048,576 bytes before encoding.
BookStack generates the export before the module checks this limit.
The MCP response is private and uses `no-store`.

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

The `BookStack host` workflow runs both modes on PHP 8.3, 8.4 and 8.5 for each pull request and each push to `main`.
Pest runs on PHP 8.5. BookStack and the module run on the PHP version of the job.

## License

GNU Affero General Public License version 3 only (`AGPL-3.0-only`). See [LICENSE](LICENSE).
