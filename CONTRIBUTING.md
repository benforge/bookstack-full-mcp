# Contributing

Use this page to set up the development tools, change the code test-first, run the checks, and report a problem.
To install and use the module, see the [README](README.md) and the [user guide](docs/guide/index.md).
The [release notes](CHANGELOG.md) list the tested versions.

## Set up

Run the Composer commands from the root of the repository:

```sh
composer install
composer check
```

The development tools have their own lock file. They are not part of the module.
Add a production dependency only after the maintainers approve it.

## Make a change

1. Write a test for the behavior. Run it and check that it fails for the expected reason.
2. Write the smallest change that makes the test pass.
3. Run `composer check`. It must pass before you open a pull request.

Write commit messages in the [Conventional Commits](https://www.conventionalcommits.org/) format.
The code in `src/` must run on the oldest PHP version that the release notes list. PHPStan and Rector check this target.

In the pull request, give the full SHA of the commit, each command that you ran, and its result.

## Checks

`composer check` runs the commands of the `check` script in `composer.json`.
`composer insights` gives a PHP Insights measure. It does not block a change.

### Module dependencies

The `require` section of `composer.json` lists the production dependencies of the module.
The BookStack host provides some of them, such as `laravel/framework` and `guzzlehttp/guzzle`.
`scripts/build-module.php` builds the module folder for one BookStack host.
Its vendor folder holds only the packages that the host does not provide.
The lock file of the host does not change.

### HTTP checks of the installed module

The checks in `tests/Http` install the module in a disposable BookStack instance and call it over HTTP.

1. Install BookStack in a separate folder with `composer install --no-dev`.
2. Set `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` for an empty test database.
3. Run the checks without and with the BookStack route cache:

   ```sh
   HTTP_TEST_BOOKSTACK=BOOKSTACK_FOLDER tests/Http/bin/run-installed.sh 0
   HTTP_TEST_BOOKSTACK=BOOKSTACK_FOLDER tests/Http/bin/run-installed.sh 1
   ```

`BOOKSTACK_FOLDER` is the BookStack folder.
The script builds the instance in a new private folder, runs the checks, then stops its processes and removes the folder.
The header of `tests/Http/bin/run-installed.sh` lists its other settings.

### Workflow and release checks

`tests/Integration` checks the CI workflows, the contribution files, and the release scripts. Run each file from the root of the repository, for example:

```sh
python3 tests/Integration/contributing.py
```

`tests/Integration/ci-security.py` also runs [zizmor](https://docs.zizmor.sh/installation/). Put `zizmor` on `PATH`, or set `ZIZMOR` to its path.
In CI, the `zizmor` workflow audits the workflows and the Dependabot configuration when a pull request or a push to `main` changes them. A finding makes it fail.

- [MCP conformance](docs/conformance.md) tells how CI runs the official MCP conformance suite.
- [Release ZIP](docs/release-zip.md) tells how CI builds and tests the module ZIP.

## Report a bug

Use the [bug report form](https://github.com/benforge/bookstack-full-mcp/issues/new?template=bug_report.yml).
Give the BookStack version, the PHP version, the module version or commit, and the MCP client version.
Use sample data. Remove passwords, tokens, and private content.

## Report a vulnerability

Do not open a public issue. Follow the [security policy](SECURITY.md) to report it privately.

## Review and integration

A maintainer reads each change to the CI files before CI runs it.
The maintainers review the full SHA of the commit in your pull request.
When the review is favorable and CI passes, a maintainer adds that exact commit to `main`.
A maintainer gives you the result on the pull request.
