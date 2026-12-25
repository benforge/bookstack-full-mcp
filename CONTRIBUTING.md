# Contributing

Use this page to set up the development tools, change the code test-first, run the checks, and report a problem.
To install and use the module, see the [README](README.md) and the [user guide](docs/guide/index.md).
The [release notes](CHANGELOG.md) list the tested versions.

## Set up

Install these tools:

- [PHP](https://www.php.net/manual/en/install.php). The harness runs on PHP 8.5, as in CI.
- [Composer](https://getcomposer.org/download/). `composer check-platform-reqs --lock` lists the PHP extensions that the development tools need.
- [Python](https://www.python.org/downloads/) and [PyYAML](https://pyyaml.org/wiki/PyYAMLDocumentation) for the checks in `tests/Integration`. Use Python 3.10 or later.
- [zizmor](https://docs.zizmor.sh/installation/) for `tests/Integration/ci-security.py`. Use the version that `.github/workflows/zizmor.yml` sets.
- [curl](https://curl.se/download.html) and a Linux system for `tests/Integration/conformance-runner.py`. This check reads `/proc`.
- [Git](https://git-scm.com/downloads) and Bash. Some checks run them.

Then run the Composer commands from the root of the repository:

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

### Standalone checks

These checks need only the tools of [Set up](#set-up). Run each file from the root of the repository, for example:

```sh
python3 tests/Integration/contributing.py
```

- `tests/Integration/bookstack-workflow.py`
- `tests/Integration/ci-security.py`
- `tests/Integration/composer-workflow.py`
- `tests/Integration/conformance-runner.py`
- `tests/Integration/conformance-workflow.py`
- `tests/Integration/contributing.py`
- `tests/Integration/release-replay.py`

`tests/Integration/ci-security.py` runs zizmor. Put `zizmor` on `PATH`, or set `ZIZMOR` to its path.
In CI, the `zizmor` workflow audits the workflows and the Dependabot configuration when a pull request or a push to `main` changes them. A finding or a file that does not parse makes it fail.

- [MCP conformance](docs/conformance.md) tells how CI runs the official MCP conformance suite.
- [Release ZIP](docs/release-zip.md) tells how CI builds and tests the module ZIP.

### Documentation site

The `site` folder builds a documentation site with [VitePress](https://vitepress.dev/) from the guide in `docs/guide`.
Change the guide, not the site. The site adds only its home page, `site/index.md`, and its theme.
Write the guide in Markdown that GitHub shows. When commands differ by client or by system, put one block for each after the other, and give a tab name after the language, for example ```` ```sh [Claude Code] ````. The site shows these blocks in tabs.
You need [Node.js](https://nodejs.org/en/download) and npm.

Run the commands from the `site` folder:

```sh
npm ci
npx playwright install chromium
npm test
```

`npm test` builds the site, serves it on `http://localhost:4173/bookstack-full-mcp/`, and checks it with [Playwright](https://playwright.dev/docs/intro).
On Linux, `npx playwright install --with-deps chromium` also installs the system libraries of the browser.
The checks save the images of the home page in `site/captures`.

To read the site in your browser, build it and serve it:

```sh
npm run build
npm run preview
```

Then open `http://localhost:4173/bookstack-full-mcp/`.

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

### Checks with a host or a test environment

- `tests/Integration/run-installed.sh` needs the BookStack folder and the test database of the [HTTP checks](#http-checks-of-the-installed-module). Its header lists its settings.
- `tests/Integration/release-provenance.py` needs the BookStack folder of the HTTP checks in `HTTP_TEST_BOOKSTACK`. Its header lists its settings.
- `tests/Integration/provision-worktree.sh` runs `composer install` in a Git worktree without a `vendor` folder. Run it from the root of such a worktree.

## Report a bug

Use the [bug report form](https://github.com/benforge/bookstack-full-mcp/issues/new?template=bug_report.yml).
Give the BookStack version, the PHP version, the module version or commit, and the MCP client version.
Use sample data. Remove passwords, tokens, and private content.

## Report a vulnerability

Do not open a public issue. Follow the [security policy](SECURITY.md) to report it privately.

## Pull requests from forks

CI runs the workflows on the `pull_request` event of your pull request.
For a pull request from a fork, the workflows get a read-only `GITHUB_TOKEN` and no other secrets. See [workflows in forked repositories](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#workflows-in-forked-repositories).

GitHub can hold these runs until a maintainer with write access approves them. The approval setting of the repository tells which contributors need this approval. See [approving workflow runs from forks](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/approve-runs-from-forks).
If the **Require approval for all external contributors** setting is on, the workflows of each pull request from an external contributor wait until a maintainer with write access approves them. This applies also to an external contributor who has contributed before. See [approval settings for forks](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/enabling-features-for-your-repository/managing-github-actions-settings-for-a-repository#controlling-changes-from-forks-to-workflows-in-public-repositories).
Before a maintainer approves a run, the maintainer reads the changes, mainly the files in `.github/workflows/`.

An approval only lets CI run. It is not the review of your change. The review comes before integration.

## Review and integration

The maintainers review the full SHA of the commit in your pull request.
When the review is favorable and CI passes, a maintainer adds that exact commit to `main`.
A maintainer gives you the result on the pull request.
