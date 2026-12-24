# Contributing

Use this page to set up the development tools, change the code test-first, and run the checks.

## Set up

Run the Composer commands from the root of the repository:

```sh
composer install
composer check
```

The development tools have their own lock file. They are not part of the module.
The `require` section of `composer.json` lists the production dependencies of the module.
Add a production dependency only after the maintainers approve it.

## Make a change

1. Write a test for the behavior. Run it and check that it fails for the expected reason.
2. Write the smallest change that makes the test pass.
3. Run `composer check`. It must pass before you open a pull request.

Write commit messages in the [Conventional Commits](https://www.conventionalcommits.org/) format.
The code in `src/` must run on the oldest PHP version that the [release notes](CHANGELOG.md) list. PHPStan and Rector check this target.

In the pull request, give the full SHA of the commit, each command that you ran, and its result.

## Checks

`composer check` runs `composer validate`, `composer audit`, Pest, PHPStan, Rector, and the dependency analyser.
`composer insights` gives a PHP Insights measure. It does not block a change.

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

`tests/Integration` checks the CI workflows and the release scripts. Run each file from the root of the repository, for example:

```sh
python3 tests/Integration/composer-workflow.py
```

- [MCP conformance](docs/conformance.md) tells how CI runs the official MCP conformance suite.
- [Release ZIP](docs/release-zip.md) tells how CI builds and tests the module ZIP.
