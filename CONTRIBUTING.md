# Contributing

Use this page to set up the development tools, change the code test-first, run the checks, and report a problem.
To install and use the module, see the [README](README.md) and the [user guide](docs/guide/index.md).
The [release notes](CHANGELOG.md) list the tested versions.

## Set up

Install these tools:

- [PHP](https://www.php.net/manual/en/install.php). The harness runs on PHP 8.5, as in CI.
- [Composer](https://getcomposer.org/download/). `composer check-platform-reqs --lock` lists the PHP extensions that the development tools need.
- [Python](https://www.python.org/downloads/) and [PyYAML](https://pyyaml.org/wiki/PyYAMLDocumentation) for the checks in `tests/Integration`. Use Python 3.10 or later.
- [jsonschema](https://python-jsonschema.readthedocs.io/) for the MCP Registry check. Install it where `python3 -I` can import it.
- [zizmor](https://docs.zizmor.sh/installation/) for `tests/Integration/ci-security.py`. Use the version that `.github/workflows/zizmor.yml` sets.
- [curl](https://curl.se/download.html) and a Linux system for `tests/Integration/conformance-runner.py`. This check reads `/proc`.
- [Git](https://git-scm.com/downloads) and Bash. Some checks run them.

Prepare the [HTTP test bench](#http-checks-of-the-installed-module).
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

You can use AI tools for a contribution. You must understand and test your change. The same review applies.

Write commit messages in the [Conventional Commits](https://www.conventionalcommits.org/) format.
See [the commit check](scripts/check-commits.py) for the required Git identity and the terms that CI rejects in commit messages.
The code in `src/` must run on the oldest PHP version that the release notes list. PHPStan and Rector check this target.

In the pull request, give the full SHA of the commit, each command that you ran, and its result.

## Checks

The [badge script](scripts/badges.py) uses CI results for the commit on `main` and the last completed nightly mutation run.
The [workflow](.github/workflows/badges.yml) renders the images with [badge-maker](https://github.com/badges/shields/tree/master/badge-maker#as-a-library).
The PHPStan badge shows the [analysis level](phpstan.neon) when all dependency sets pass.
The [PHP Insights](phpinsights.php) badges show the lowest score across dependency sets for each category.
Quality, architecture and style measure the share of rules without findings.
Simplicity measures the share of file and complexity rule pairs without a finding.

`composer check` runs the commands in the `check-steps` script in `composer.json`.
`composer check`, `composer coverage`, `composer mutation` and `scripts/check-http.sh` take the repository lock `harness.lock` in the Git common folder themselves: one of these commands runs at a time in all the worktrees, and a command waits at most 7 minutes, then stops with exit code 75.
Pest runs the unit tests, the PHP and security presets, and the module architecture tests.
PHPStan uses Larastan and a Testbench application with the BookStack user model from the stubs.
Rector checks the PHP target and the selected Laravel rules.

PHP Insights checks `module/`, `src/`, `tests/` and `scripts/` against the minimum scores in [phpinsights.php](phpinsights.php).
Its syntax check reads more files: it runs `parallel-lint` on all the `.php` files below the repository root, Blade views and folders that Git ignores included.
It skips only the `vendor`, `tests`, `Tests`, `test` and `Test` folders directly below the root.
Thus keep the BookStack folder and the work folder of the [HTTP checks](#http-checks-of-the-installed-module) outside the repository.
Run `composer insights` to see the scores and findings for this check alone.
`composer bounds` checks those same folders. A method, named function, closure or arrow function has at most 30 lines and a complexity of at most 8.
The complexity of each function counts only the decisions in its own body.
A class has at most 250 lines and an average method complexity of at most 5.
`composer markers` rejects suppressions, test skips, exclusive tests, targeted exclusions and tolerated CI failures.
It also rejects the `--do-not-fail-on-...` options of PHPUnit, because they cancel the failure settings of the configuration files.
The full harness also checks the required steps and thresholds.

### Module dependencies

The `require` section of `composer.json` lists the production dependencies of the module.
The BookStack host provides some of them, such as `laravel/framework` and `guzzlehttp/psr7`.
`scripts/build-module.php` builds the module folder for one BookStack host.
Its vendor folder holds only the packages that the host does not provide.
The lock file of the host does not change.

### Prepare the release lock

Refresh the lock before each module release and when you change the reference BookStack version or production requirements.
On `main`, [release/composer.lock](release/composer.lock) lists the packages for the next release.
For a published release, use its tag and the lock in its ZIP.

1. Get the BookStack tag in the `version` field of [the API inventory](tests/Fixtures/bookstack-api.json).
2. In a clean copy of that tag, install the host packages.

   ```sh
   composer install --no-dev
   ```

3. From the module repository root, regenerate both Composer files in `release/`.

   ```sh
   php scripts/build-module.php BOOKSTACK_FOLDER --refresh-lock
   ```

   Replace `BOOKSTACK_FOLDER` with the path to that copy of BookStack.
   The script checks the host version and uses PHP 8.3.0 as the Composer platform.
   It copies the production requirements and uses [replace](https://getcomposer.org/doc/04-schema.md#replace) for packages that BookStack supplies.

4. Review and commit the changes to `release/composer.json` and `release/composer.lock` together.
5. [Build and check the release ZIP](docs/release-zip.md) from the clean commit.

### Standalone checks

`composer check` runs all the standalone checks.
Install the tools in [Set up](#set-up) and run `composer install` first.
To run this group on its own, run this command from the root of the repository:

```sh
composer check-standalone
```

You can also run each file on its own.

- `tests/Integration/badges-workflow.py`
- `tests/Integration/bookstack-watch.py`
- `tests/Integration/bookstack-workflow.py`
- `tests/Integration/build-failures.py`
- `tests/Integration/ci-security.py`
- `tests/Integration/ci-triggers.py`
- `tests/Integration/demo-privacy.py`
- `tests/Integration/composer-cache.py`
- `tests/Integration/composer-workflow.py`
- `tests/Integration/conformance-runner.py`
- `tests/Integration/conformance-workflow.py`
- `tests/Integration/contributing.py`
- `tests/Integration/dependency-watch.py`
- `tests/Integration/integrate.py`
- `tests/Integration/release-replay.py`
- `tests/Integration/server-json.py` (run with `python3 -I`)
- `tests/Integration/test-doubles.sh`
- `tests/Integration/testbench-vendor.py`

`tests/Integration/ci-security.py` runs zizmor. Put `zizmor` on `PATH`, or set `ZIZMOR` to its path.
A candidate branch is a branch whose name matches the pattern `DEV-*`. The `*` does not match `/`, so a push to `DEV-1/change` starts no workflow.
Pull requests and pushes to `main` or a candidate branch start the Composer, BookStack host and MCP conformance workflows.
These workflows supply the nine required status checks of `main`.

- `Composer harness` on PHP 8.5 with `locked`, `lowest` and `latest`
- `BookStack host` with `locked` on PHP 8.3, 8.4 and 8.5
- `MCP conformance` for `2025-06-18`, `2025-11-25` and `2026-07-28`

Only the three `locked` host jobs run on these pushes and pull requests.
Nightly and manual BookStack runs add three `latest` host jobs, one per PHP version.
Only these jobs audit the resolved BookStack lock file.
If only the BookStack dependency cooldown or advisories cause a `latest` host failure, you can merge without waiting or making a fix.
Fix any incompatibility between the module and BookStack.

To run all six host jobs on demand, use the [GitHub CLI](https://cli.github.com/manual/gh_workflow_run).

```sh
gh workflow run bookstack.yml --ref BRANCH
```

Replace `BRANCH` with the branch name on GitHub.

The same pushes and pull requests also start the optional `zizmor` workflow when any file under `.github/` changes.
It audits workflows, actions and the Dependabot configuration. A finding or a parse error in an audit input makes it fail.
They also start the optional Documentation site workflow if a file in `site/**`, `docs/guide/**` or `.github/workflows/site.yml` changes.
It runs the commands of the [documentation site](#documentation-site) and `npm audit`. The failure of one command makes it fail.

Use a candidate branch with `scripts/integrate.py ci` to start the checks on push.
If a check is missing, `ci` warns when the branch name does not match the pattern.
The `ci` and `land` commands exit with code 2 if the branch rules specify no required checks.
If the push changes the `.github` tree, `ci` waits for the zizmor job on the candidate commit.
Both commands use that job when it exists.
They can reuse a successful run only if the push leaves `.github` unchanged and the candidate has no zizmor job.
The entire `.github` tree must match the tree from that run.

The integration script limits each command to 420 seconds by default.
Use `--timeout S` to set a different limit in seconds.
Use a positive integer. Zero exits with code 64 before any push.
If the command times out or loses the API connection outside a TLS error, it exits with code 75.
Repeat the same command to resume.
If the API client reports a TLS error, the command exits with code 2 and prints the reason.
This includes a TLS handshake that the server interrupts.
Check the cause before you run the command again.
For a certificate that the client does not trust, a repeat gives the same error until the certificate or the local trust changes.

On a push to `main`, each workflow first looks for a successful push or pull request run of that workflow on the same commit.
If the lookup fails or finds no match, the workflow runs its full checks.
If it finds a match, the workflow skips the checks. The `zizmor` and Documentation site workflows stop there.
Each required job looks up its Composer cache key. If the key is missing, the job installs dependencies and builds the module.
It checks the package archives before it saves the cache.

- [MCP conformance](docs/conformance.md) tells how CI runs the official MCP conformance suite.
- [Release ZIP](docs/release-zip.md) tells how CI builds and tests the module ZIP.

### Dependency watch

Dependabot follows the actions of the workflows and `composer.lock`.
The [Dependency watch](.github/workflows/dependency-watch.yml) workflow checks the rest each Tuesday at 05:41 UTC.
Its `packages` job runs `scripts/dependency-watch.py`:

- It downloads the module ZIP of the latest release and reads its `composer.lock`. If the ZIP has no lock, it reads `vendor/composer/installed.json`. If the ZIP lists no package, does not decompress, or comes from a release without a valid tag, a `Module ZIP` row makes the check incomplete. The tag must also be the version in the name of the ZIP, `bookstack-full-mcp-VERSION.zip`, as `scripts/build-release.php` names it. Without a valid tag, or with another tag, the name of the ZIP labels its packages.
- It looks for the advisories of each package with `composer audit`, in the [global advisory database](https://docs.github.com/en/rest/security-advisories/global-advisories) of GitHub and in the [advisories of the source repository](https://docs.github.com/en/rest/security-advisories/repository-advisories). An advisory of the source repository can be missing from the two databases. The source URL, the GitHub archive URL or the `support.source` URL of the package gives its repository. If none of them is a GitHub repository, the check is incomplete.
- An advisory without a valid ID or a `withdrawn_at` field makes the check incomplete. Only `null` tells that the advisory is not withdrawn: another value must be a valid date. An affected package must give its ecosystem in lowercase letters, such as `composer`, and a name without spaces. Otherwise, the check is incomplete. An advisory of the source repository that does not give its affected package or its version range also makes the check incomplete. The verdict gives its ID when the advisory has a valid one.
- It compares each package with its latest stable release on Packagist. If the `version` and the `version_normalized` of a release do not give the same version, the check is incomplete. A stable `version` with a prerelease or development `version_normalized` is such a case.
- It compares each version of `.github/pinned-versions.json` with the latest release of its source: Packagist, Docker Hub in the same series (for example `8.4`), the Node.js LTS releases of the same major version, the GitHub releases of Composer, and PyPI.
- The source must list the current version. Otherwise, the check is incomplete. The row keeps the latest release that the source gives, and `outdated` if a newer release is 7 days old or more.
- A newer release fails the check 7 days after its release date, as Dependabot does. Before that, it shows in the report only.
- For a Packagist package, only the latest release that the PHP platform can install counts: the check fails 7 days after its release date. A newer release that the PHP platform cannot install shows in the `Latest` column, but it does not fail the check: no action is possible on it.
- Docker Hub gives the date of the last update and of the last push of a tag, not the date of its first push. The check counts the 7 days from the older of these two dates. When Docker Hub pushes a tag again, its 7 days start again.
- A newer release without a date makes the check incomplete. If another newer release is 7 days old or more, the verdict gives `outdated` and the missing date.
- Packagist and Docker Hub can leave out a date. A date in another format, a date in the future, or a date that Node.js, PyPI or GitHub does not give, makes the check incomplete.

Its `zizmor` job runs zizmor with the online audits, such as `known-vulnerable-actions`. GitHub sends no alert for an action that a workflow pins by SHA.

The summary of the run has a table with the element, its version, the latest stable release, the advisories and the verdict.
For a Packagist package, the verdict gives `latest installable: VERSION` when the PHP platform cannot install the latest stable release. `VERSION` is the latest release that `composer outdated` finds for the PHP platform of the ZIP, or for the lowest PHP version of `composer.json` for a pin.
The verdict `outdated`, `new version under 7 days` or `up to date` counts the release `VERSION` only.
If `composer outdated` fails, the row gives the latest release and the error, without this verdict.
An advisory makes the run fail, whatever `VERSION` is.
An outdated version, a gap in the list or an incomplete check also makes the run fail.
The check fails closed. It validates each field of a source that it uses: its presence, its type, its format, a date that is not in the future, a complete list of pages, the ID, the ecosystem, the package name and the withdrawal of an advisory, and the tag of the release.
A GitHub list must give a `Link` header that the check reads in full, such as `<URL>; rel="next", <URL>; rel="last"`, or no `Link` header on its last page. The check reads all the `Link` fields of a page together, as one list. Each Docker Hub page must give the same `count` and a `next` field. Only `null` ends the pages. Another `next` value must be a Docker Hub URL: an empty string or another URL makes the check incomplete.
A Composer package name of an advisory must have the form `vendor/project` of Composer. A Docker Hub tag must have a valid name, not an empty one.
A value that is missing, not valid or not consistent, and any error of a source, make the check incomplete. The check reads each repository, page, entry and PyPI file of a source alone. The row gives the error and keeps the values that the check validated, such as an advisory or a proven delay. A line under the table counts the incomplete rows.
A release list with an error never gives `up to date` or `new version under 7 days`. An advisory source with an error never gives `none`. For Node.js, the release list gives the security releases.
An empty or unreadable `.github/pinned-versions.json` gives a `Pinned versions` row that makes the check incomplete.

Each entry of `.github/pinned-versions.json` gives the name at the source, the source, and the `file:line` of each pin.
Its optional `aliases` give the other names of its pins, for example `mysql` for `library/mysql`.
When you add, move or remove a version that you pin by hand, update the list.
`tests/Integration/dependency-watch.py` fails if a pin is not in the list, if a listed line has no pin or the pin of another name, or if an entry has two versions.
Names compare as pip does: the case and the runs of `-`, `_` and `.` do not count.
It finds these pins: an exact constraint in `composer.json`, an image tag, a `*-version` input with a full version, a `tools` entry of setup-php, a pip requirement with `==` and optional extras, and the `version` input of an action. The action of its step gives the name of a `version` input.
It reads the requirements of the `install`, `download`, `wheel` and `lock` commands of pip, after the general options of pip, of their here-documents, and of the files named like `requirements.txt` or `ci-constraints.txt`. It joins a line that ends with a backslash and the next line. It skips each output redirection and its target, such as `>pip.log` or `2>&1`, and reads the next arguments. A command ends at `;`, `&`, `|` or `)`. Another operator before the end of the command, such as an input redirection `<` or a process substitution `<(...)`, makes the test fail.
There, the only form of a requirement is `NAME [EXTRA] == VERSION` or `===`, with optional spaces and optional extras. Another form, such as `NAME>=VERSION`, `NAME (==VERSION)`, an environment marker or a variable, makes the test fail. A requirement file that the check does not read, such as `-r tools.txt` or a file at a URL, also makes the test fail.
It does not read the folders of `.gitignore` or the fixtures in `tests/Integration/`.

To check another ZIP, for example a test ZIP, give its URL:

```sh
gh workflow run dependency-watch.yml -f zip=URL
```

To run the check on your computer, run this command from the root of the repository:

```sh
GITHUB_REPOSITORY=benforge/bookstack-full-mcp python3 scripts/dependency-watch.py
```

Without `GH_TOKEN`, a run uses about 30 of the 60 GitHub API requests that GitHub allows each hour.

### Update the route matrix for a BookStack release

1. Read the **BookStack API watch** report in GitHub Actions. `scripts/bookstack-watch.py` compares routes, validation rules and source files with the pinned inventory.
2. Check the changed controllers for input, response and permission changes. Compare each affected tool with REST for the same account in `tests/Http/`.
3. Generate the inventory from a clean installation of the target tag. Replace `BOOKSTACK_PATH` with its directory.

   ```sh
   php scripts/bookstack-inventory.php BOOKSTACK_PATH > tests/Fixtures/bookstack-api.json
   ```

4. Update the expected tag in [RouteInventoryTest.php](tests/Unit/Mcp/RouteInventoryTest.php) and the catalog for the supported release.
5. Keep one row per method and path in the [route matrix](docs/routes.md). Include all tools, input and response variants, permissions and scopes.
   Copy the exact Pest name from the HTTP test. Separate tools with a comma and space and test references with `<br>`.
6. [Prepare the release lock](#prepare-the-release-lock) with the target tag.
7. Run the [checks](#checks). The unit suite reports missing and extra routes and checks the tools and test references in each row.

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

`npm test` also checks the recorder of the [demonstration films](#demonstration-films), so it needs `ttyd` and `ffmpeg`.

`npm test` builds the site, serves it on `http://localhost:4173/bookstack-full-mcp/`, and checks it with [Playwright](https://playwright.dev/docs/intro).
On Linux, `npx playwright install --with-deps chromium` also installs the system libraries of the browser.
The checks save the images of the home page and of the keyboard focus in `site/captures`.

To read the site in your browser, build it and serve it:

```sh
npm run build
npm run preview
```

Then open `http://localhost:4173/bookstack-full-mcp/`.

### HTTP checks of the installed module

The [coverage badge](scripts/badges.py) shows the lowest [executable line coverage](scripts/check-line-coverage.php) across dependency sets.

The checks in `tests/Http` install the module in a disposable BookStack instance and call it over HTTP.
The full harness runs them with and without the route cache.
The coverage check runs the Pest `Unit` suite in `tests/Unit`, then the `Http` suite in both modes.
The `Unit` report defines which lines count as executable.
The check combines coverage from both suites using the branch map from `php-code-coverage`.
When an HTTP request runs one line of a multiline branch, the check counts all executable lines in that branch as covered.
After the totals for covered and executable lines, the check lists uncovered lines by file.
Paths are relative to `src/`. For example, `Uncovered: OAuth/Token.php: 12-14, 20` means that no test ran lines 12 through 14 or line 20.
The check fails if any executable line of `src/` is uncovered or if a report is missing.
Enable PCOV on the PHP executables that run Pest and BookStack.

1. Install BookStack in a separate folder outside the repository with `composer install --no-dev`.
2. Start a private MySQL test service with sample data only.
3. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for that service.
4. Give the test account permission to create, use and drop databases with names that start with `bsfm_`.
5. Set `HTTP_TEST_BOOKSTACK` to the BookStack folder.
6. Set `HTTP_TEST_WORK` to a writable private folder on disk, outside the repository.
7. Run `composer check`.

Set `HTTP_TEST_PROCESSES` to the number of Pest workers per HTTP mode. The default is 1.
Both modes run at the same time. Set the value to 2 for four HTTP workers in total.
The unit suite runs first and uses the same total process budget.

Each HTTP worker uses its own database, BookStack folder and loopback ports.
The runner stops the worker services, drops their databases and removes their folders on exit.
The header of `tests/Http/bin/run-installed.sh` lists the settings for standalone HTTP runs.

### Mutation tests of OAuth and the rights

The [security badge](scripts/badges.py) shows the lowest share of mutants the tests kill across dependency sets for the OAuth and rights batches combined.
The project badge measures this share across [all batches](tests/Mutation/batches.json) with locked dependencies.
It appears when the batches cover every source file and the score reaches the [display threshold](scripts/badges.py).
At the green threshold, it replaces the security badge. Missing or failed nights show both badges in red.

`composer mutation` runs Pest mutation tests on the OAuth and rights code. `composer check` does not run them.
It uses the settings of the [HTTP checks](#http-checks-of-the-installed-module).
[tests/Mutation/batches.json](tests/Mutation/batches.json) divides the code into batches. Each batch has its route cache mode and its minimum score.
Each PHP file of the two domains is in exactly one batch.
Each batch has one test suite with the same name in [phpunit.mutation.xml](phpunit.mutation.xml).
Add a test file only to the suite of its batch. Use a `<file>` element for each file.
A `<directory>` element would add future tests to all suites that include that directory.
A mutation suite runs its files in the order of its `<file>` elements. `tests/Http/TokenLifecycleTest.php` deletes the module tables and creates them again.
After it, the server refuses the tokens that `OAuth::token()` keeps for the Pest process (HTTP 401).
Thus put each file that calls `OAuth::token()` before `tests/Http/TokenLifecycleTest.php`, in alphabetical order, as in the HTTP suite.
`composer mutation` checks the batches and suites before it runs the first batch.
The check fails when a batch score is below or above its minimum, when the report of a batch is missing, or when a mutant times out.
When a batch score is above its minimum, the check gives the score rounded down to two decimal places.
Raise the minimum of the batch to this score in `tests/Mutation/batches.json`.
Pest counts a mutant that times out as killed in the score, so the check refuses it.

Pest also counts as killed each mutant process that exits with a code other than 0, whatever the cause.
`scripts/coverage-php.sh` records the exit code, the mutated file, the `TEST_TOKEN` and a JUnit log of each Pest process of a mutant.
`scripts/check-mutation.sh` deletes the reports folder of the run, and the records with it, each time it exits. Nothing stays after the run, and CI keeps no records.
The message of a refused batch is the only trace of its records.
The check refuses a batch in each of these cases:

- The number of processes that exit with 0 differs from the untested mutants of the report, or the number of the other processes differs from its tested mutants.
  The message gives the two numbers that it compares.
- A process that exits with a code other than 0 has no JUnit log, or its log has no failed test.
  The message gives the mutated file, the exit code and the slot of the process.
- The first failure of the failed test is a test bench error. A test bench error is a condition that depends on no response of the module, on no data of the module and on no file that it changes, for example a missing fixture file.
  A real kill is a failed expectation or an error that depends on the module.
  One message covers all the mutants that the same origin of failure killed. It gives their number, one example of a failed test and the origin of the failure.

The classes in `tests/Http/Support` throw `BenchError` for a test bench error, and only for this.
Throw another exception when the condition depends on a response or on the data of the module, for example in `Json.php`.

#### Control run on the original code

A test can fail on a mutant for a reason that has no link with the mutant.
For example, a slot is badly installed, the filtered tests depend on their order, or an earlier mutant left a state.
The mutant process then counts as killed, and the score is too high.
After a batch that passed the checks above, `scripts/check-mutation.sh` runs each test that killed a mutant again, on the original code, in the slot of the mutant.
It starts one Pest process for each slot, with `--filter` on the tests that killed a mutant in this slot, on the CPU of the slot.
It gives the pattern as its own argument (`--filter <pattern>`), not as `--filter=<pattern>`: the option parser of PHPUnit cuts the second form at the first equal sign, and a test name with `=` then gives an invalid pattern and no test runs.
The processes of the slots run at the same time. `scripts/check-mutation-control.php` prints their plan and reads their results.
A process leaves its JUnit log and its exit code in the records folder of the batch, as `control-<slot>.xml` and `control-<slot>.status`.
A batch with no killed mutant has no control run.

The plan comes from the report check, not from a second reading of the records.
The report check reads the records and their JUnit logs once. It validates them, and it builds the plan from the same objects.
When `scripts/check-mutation-report.php` accepts the report, it saves the killed mutants that the report counts in `control-plan.json`, in the records folder.
The plan is an object with the list `kills`. Each kill has the slot, the record, the exit code, the mutated file and the failed test of one killed mutant.
The report check refuses the batch if the number of records with an exit code other than 0 differs from the number of killed mutants that the report counts.
A record or a JUnit log that changes or disappears after the report check cannot change or remove a kill of the plan.
The plan step prints the filters of the saved plan and does not read the records again.
`scripts/check-mutation.sh` keeps the SHA-256 digest of `control-plan.json` as a witness, and gives it to the final check.
A batch with no killed mutant has a plan with an empty list of kills, and its final check passes.

The final check compares the control runs with this plan, in both directions.
A diagnostic names a mutant by its mutated file and its record, for example `src/OAuth/Schema.php (record aB3xK9pQ)`.
The record is the name of its file in the records folder.
Two mutants of the same file have two references. Only the runs of the same test in the same slot count once.

The control run has two steps that print diagnostics: the plan step and the final check.
The plan step is the `plan` action of `scripts/check-mutation-control.php`.
It refuses the batch when the plan is missing, is not readable, or is not an object with a list of kills (for example `{}` or `[]`).
It prints `The plan of the control run is missing or unreadable (control-plan.json).` on the error output.
This message names no batch, no slot and no mutant. `scripts/check-mutation.sh` then prints `Control of batch <name>: exit 1`, with the batch name.

The final check is the `verify` action. It prints one line for each problem. Each line starts with `Batch <name>:`.
A line names the slot and the mutants, each with its file and its record, when the check can identify the mutants.
The cases below say which lines do not name them.

The final check refuses a batch in each of these cases.

- The plan is missing, is not readable, or is not an object with a list of kills (for example `{}` or `[]`). The message names the batch and the file `control-plan.json`, and no slot and no mutant.
- The digest of `control-plan.json` differs from the digest that the shell took right after the report check accepted the report. The message names the batch and the file, and no slot and no mutant.
- A test that killed a mutant fails on the original code in its slot. The message names the test, the slot and the mutants that it killed.
- A test does not run, or is skipped. The message names the test, the slot and the mutants that it killed.
- A control run has no JUnit log, or its log is not readable, or its exit code is missing.
  This includes a control run that the time limit stopped. The check fails closed.
  The message names the slot and the mutants that the tests of this slot killed.
- A control run exits with a code other than 0 and none of the tests that killed a mutant failed in it.
  The message names the slot, the exit code and the same mutants.
  This includes a control run that skipped a test or did not run it: the batch gets this message after the message of the test.
- The JUnit log of a killed mutant gives no class or name for its failed test, so the control run cannot select it. The message names the mutant and its slot.
- A control process exits with a code other than 0. The shell refuses the batch, also when the files of the control run look correct.
- After the plan, the record or the JUnit log of a planned kill is missing or not readable. The message names the mutant and its slot, and says "missing or unreadable".
  This is the case of a record that is missing or truncated, and of a JUnit log that is missing or is not XML.
- After the plan, the record or the JUnit log of a planned kill is readable but different. The message names the mutant and its slot, and says "changed" with what changed in brackets.
  The check compares the exit code, the mutated file, the slot and the failed test, for example `exit code 1, now 2`.
  A JUnit log that is valid XML and has no failed test gives `its JUnit log has no failed test`.
  A record whose exit code is 0 gives `exit code 1, now 0`.
- After the plan, a record gives a killed mutant (an exit code other than 0) that the plan does not have. The message names the mutant and its slot.
- After the plan, a record that is not readable is not in the plan. The message names the file of the record, and no slot and no mutant, because the check cannot read the mutant from it.
- A control run left `control-<slot>.xml` or `control-<slot>.status` for a slot that has no planned test. The message names the slot, and no mutant, because the plan has no mutant for this slot.

The checks of the evidence of the kills refuse the batch also when the control run passes, and also when it failed a test.

The time limit of the batch covers all its phases: the mutants, the check of the report, the plan, the control run and the final check.
The control run gets the time that the earlier phases left, and it has at least 1 second.
Only the Pest processes run under `timeout`. After the final check, `scripts/check-mutation.sh` compares the whole duration of the batch with its limit.
It prints `Batch <name>: took <seconds> s, over its limit of <limit> s.` and refuses the batch, before it prints the status of the batch.
A batch that exceeds its limit is a refusal.
The control run adds a few seconds to a batch, because it runs only the tests that killed a mutant, once for each slot, and not the mutants.
On the local test bench it added 6 seconds to `oauth-schema` (76 mutants, 3 tests in each of 2 slots, 2 CPUs), and 5 seconds to `rights-authenticate` (101 mutants, 17 test runs in 2 slots, 2 CPUs), measured before the plan was saved.
The line `Control of batch <name>: exit <code>, <seconds> s` gives the duration of each run.

To run some batches only, give their names:

```sh
composer mutation -- oauth-schema rights-routing
```

`HTTP_TEST_PROCESSES` gives the number of CPUs for each route cache mode.
The batches of the two modes run at the same time.
The `rights-module` batch uses only the first CPU of its mode for Pest.
Each request runs the module bootstrap, so some mutants repeat almost the full HTTP suite.
Running one mutant at a time keeps the load close to the initial run that sets the timeout.
The time limit for each batch is 1.5 times the longest measured duration, rounded up to the next minute.

- **1 CPU per mode**. The limit is 27 minutes. [Run 52093105817](https://github.com/benforge/bookstack-full-mcp/actions/runs/52093105817) took 1067 seconds for `oauth-authorize`.
- **2 or more CPUs per mode, `rights-module`**. The limit is 16 minutes (960 seconds). With 4 CPUs per mode, [run 52266775384](https://github.com/benforge/bookstack-full-mcp/actions/runs/52266775384) took 614 seconds with the `locked` dependencies.
- **2 or more CPUs per mode, `rights-routing`**. The limit is 14 minutes (840 seconds). With 4 CPUs per mode, [run 52558193494](https://github.com/benforge/bookstack-full-mcp/actions/runs/52558193494) took 527 seconds with the `locked` dependencies.
- **2 or more CPUs per mode, all other batches**. The limit is 11 minutes (660 seconds). With 4 CPUs per mode, [run 52245404407](https://github.com/benforge/bookstack-full-mcp/actions/runs/52245404407) took 431 seconds for `oauth-grant-store` with the `latest` dependencies.

### Harness in CI

In a full run, each Composer job runs `composer check`. Each BookStack host job runs the HTTP checks of the two route cache modes at the same time.
These jobs set `HTTP_TEST_PROCESSES` to 2, so that the four Pest workers use the 4 CPUs of the runner.

The mutation batches run in their own jobs of the Composer workflow:

- A push or a pull request runs no batch.
- The nightly run runs all the batches.
- A manual run runs the batches of its `mutation` input: `all`, or batch names separated by spaces. Without a value, it runs no batch.

For a manual run with batches, Composer looks for a successful push run on the same commit.
If it finds one, it uses that result and skips the three harness jobs, including the coverage check.
If the lookup fails or finds no match, all three harness jobs run.
An empty input or an input with only spaces always runs the harness.

The first job checks the manifest for the requested batches and gives their names to the mutation jobs.
A manual run with a batch name that the manifest does not have fails this job and starts no other job.
Each batch has a job on a 4-CPU runner in each resolution, `locked`, `lowest` and `latest`.
At most 11 mutation jobs run at the same time. With the 3 Composer jobs and the 6 host jobs of the nightly run, the run stays within the limit of 20 jobs at the same time for the account.

Wait for the Composer workflow on the push to pass before you start a manual run with batches.
To run the `oauth-schema` batch on the branch `BRANCH`, use this command.

```sh
gh workflow run composer.yml --ref BRANCH -f mutation=oauth-schema
```

The [Composer](.github/workflows/composer.yml), [BookStack host](.github/workflows/bookstack.yml),
[MCP conformance](.github/workflows/conformance.yml) and [zizmor](.github/workflows/zizmor.yml) workflows
give the measurement or estimate for each job’s `timeout-minutes` limit.
The mutation job limit includes setup time. The batch limit applies only to the batch.

### Checks with a host or a test environment

`composer check` runs the guard probes in `tests/Integration/marker-harness.sh`, `tests/Integration/source-bounds.sh`, `tests/Integration/coverage-harness.sh`, `tests/Integration/coverage-http.py`, `tests/Integration/check-policy.sh` and `tests/Integration/harness-lock.sh`.
Each item of this list gives the CI job that runs its checks. A failure of one of these checks makes the job fail.
On a push to `main` of a commit with a successful run, the job skips them, as its other checks.

- `tests/Integration/architecture-harness.sh` and `tests/Integration/http-harness.sh` need a disposable copy with Composer dependencies and a private `TMPDIR`. Each Composer harness job runs them in its copy.
- `tests/Integration/script-analysis.sh` checks the analysis scope in a disposable copy with Composer dependencies and a private `TMPDIR`. Each Composer harness job runs it in its copy.
- `tests/Integration/php-harness.sh` needs a disposable copy with Composer dependencies and a private `TMPDIR`. Each Composer harness job runs it in its copy.
- Run `tests/Integration/parallel-http.sh success` and `tests/Integration/parallel-http.sh failure` on the HTTP test bench to check worker isolation and cleanup. The success case needs PCOV. The `BookStack host (PHP 8.5, locked)` job runs it. The `Composer harness (PHP 8.5, latest)` job runs the failure case.
- `tests/Integration/run-installed.sh` needs the BookStack folder and the test database of the [HTTP checks](#http-checks-of-the-installed-module). Its header lists its settings. The `BookStack host (PHP 8.4, locked)` job runs it.
- `tests/Integration/release-provenance.py` needs the BookStack folder of the HTTP checks in `HTTP_TEST_BOOKSTACK`. Its header lists its settings. The `Composer harness (PHP 8.5, locked)` job runs it.
- `tests/Integration/provision-worktree.sh` runs `composer install` in a Git worktree without a `vendor` folder. Run it from the root of such a worktree. The `Composer harness (PHP 8.5, locked)` job runs it in a new worktree of its checkout.

## Demonstration films

The films of the demonstrations show real requests in Claude Code CLI, with the module in a real BookStack.
The scripts in `scripts/demo` recreate the data and film a demonstration.
You need:

- PHP, MySQL and a BookStack v26.12.1 folder with its production dependencies, as for the [HTTP checks](#http-checks-of-the-installed-module);
- Node.js, npm and the Playwright of the site (`npm ci`, then `npx playwright install chromium` in `site`);
- [Claude Code CLI](https://code.claude.com/docs/en/setup), [ttyd](https://github.com/tsl0922/ttyd) and [ffmpeg](https://ffmpeg.org/download.html).

Do not enable or start a `ttyd` service.
The recorder starts `ttyd` for each film, on the loopback interface only and for one client, its own page.
It stops `ttyd` at the end of the film, also after a failure.

### Recreate the data

`scripts/demo/company.json` is a fictitious IT company, Quillfield IT: 3 shelves, 8 books, 40 pages, tags, dated revisions, 4 accounts and the roles HR and Support.
All the names are fictitious, and all the addresses are under `example.com`.
The rights of the page "Salaries 2027" let only the role HR see it.
BookStack always gives the system role Admin access to all the content, so Morgan Lee, the Admin account, also sees the page.
`scripts/demo/incident-notes.md` is the input of the first demonstration.

`scripts/demo/bench.sh up` builds a BookStack instance with the module when the work folder has none, then runs `scripts/demo/seed.php` and starts BookStack on `127.0.0.1`.
The header of `bench.sh` lists its settings. Run the commands of this section from the root of the repository. For example:

```sh
cd /path/to/repository
export DEMO_BOOKSTACK=/path/to/bookstack DEMO_PORT=8080
export DB_DATABASE=bsfm_demo DB_USERNAME=demo DB_PASSWORD=...
scripts/demo/bench.sh up /path/to/work
```

`scripts/demo/bench.sh down /path/to/work` stops BookStack.
It stops only the server of this work folder: when `bookstack.pid` names another process, it sends no signal and says so.
When the server does not stop in time, it keeps `bookstack.pid` and exits with 1.
When BookStack does not answer in `DEMO_START_TIMEOUT` seconds after `bench.sh up` starts it, `bench.sh up` stops it and exits with 1.
This also applies to a server that accepts the connection but does not answer.

Each run of `seed.php` gives the same state.
It removes all the content and the audit log, then creates the data again with fixed dates.
It keeps the IDs of the accounts, so their OAuth connections stay valid.
The passwords of the accounts are in `/path/to/work/accounts.json`.
To film a new version of the module, run `bench.sh down`, remove `/path/to/work/instance`, then run `bench.sh up` with `DEMO_MODULE_ZIP` set to the release ZIP.

### Connect Claude Code

BookStack must run: start it with `bench.sh up`.
Use a separate profile and a working folder that contains only a copy of `scripts/demo/incident-notes.md`:

```sh
export CLAUDE_CONFIG_DIR=/path/to/profile
claude auth login --claudeai
cd /path/to/stage
claude mcp add --scope local --transport http bookstack-demo http://127.0.0.1:8080/mcp
node /path/to/repository/scripts/demo/connect.mjs bookstack-demo /path/to/work/accounts.json morgan.lee@example.com
claude
```

`connect.mjs` signs in to BookStack as the account and approves the consent in a headless browser.
It prints only the step and the exit code of `claude mcp login`, never its output, the URL or a token.
Then start `claude` once in the working folder and trust the folder.
`claude mcp list` must show `bookstack-demo` as connected.
Then stop BookStack:

```sh
cd /path/to/repository
scripts/demo/bench.sh down /path/to/work
```

### Film a demonstration

`scripts/demo/scenarios` has the requests of each demonstration, in English.
`bench.sh run` recreates the data, starts BookStack, runs the recorder with the scenario and an output folder, then stops BookStack, also when the recorder fails.
It keeps the instance for the next film, and exits with the exit code of the recorder:

```sh
cd /path/to/repository
export DEMO_STAGE=/path/to/stage DEMO_EMAIL=morgan.lee@example.com
scripts/demo/bench.sh run /path/to/work node scripts/demo/record.mjs scripts/demo/scenarios/1-notes-to-book.json /path/to/film
```

`bench.sh run` gives the URL of BookStack and the accounts file to the recorder in `DEMO_URL` and `DEMO_ACCOUNTS`.

The recorder opens one page of 1280x720 pixels: Claude Code in `ttyd` on the left, BookStack on the right.
It types each request, waits until Claude Code is idle, and shows the BookStack page of the scenario.
Claude Code runs with the tools of `bookstack-demo` allowed, without the account and the folder on the screen, and without the MCP servers of the claude.ai account.
The header of `record.mjs` lists its settings.

Then the recorder:

1. writes the text of the terminal and of BookStack in `terminal.txt` and `bookstack.txt`. The terminal text has each screen with all its lines, and a line that the terminal cuts stays one line;
2. runs `scripts/demo/privacy-check.py` on them. It refuses an address outside `example.com`, a token and a secret JSON field, also when a line cut hides them, when a JSON field has its key, its colon and its value on different lines of one screen, or when a JSON escape such as `\u0061` writes a character. It also refuses an empty capture;
3. cuts the waits: each part of the film that does not change for more than 2 s keeps 1 s;
4. writes `film.mp4` and `film.gif`. The GIF must be under 10 MB, the limit of GitHub. It lists the cut waits and their length, also in `cuts.txt`.

The log of the recorder gives only the steps, the lengths and the reason of a failure, never a request or a captured text.
After each failure, also a refusal, a request that does not end in `DEMO_TIMEOUT` seconds or a read of the page that fails, the recorder runs the privacy check on what it captured, then removes the captures, the raw video and the film.
It removes them also when the privacy check fails. When it cannot remove an output, it gives the name of the output and the error code, and exits with 1.
When the scenario, the accounts file or `DEMO_TERMINAL` is not valid JSON, the recorder and `connect.mjs` exit with 1 and give only the name of the file or of the variable, and the reason.

Write under the image that the waits are shorter.
Before you publish a film, look at each frame for an address, a token or a real name.

## Publish a release to the MCP Registry

Set `version` in [server.json](server.json) to the exact version in [the module manifest](module/bookstack-module.json).
Each BookStack installation has its own endpoint.
The registry entry links to the [ZIP installation instructions](docs/guide/install.md#install-the-zip).

1. Install `mcp-publisher` as described in the [official publishing guide](https://github.com/modelcontextprotocol/registry/blob/main/docs/modelcontextprotocol-io/quickstart.mdx).
2. Check the entry locally from the root of the repository.

   ```sh
   mcp-publisher validate --offline
   ```

3. Get the maintainer's approval to publish this version to the registry.
4. Sign in with the GitHub account that owns the `io.github.benforge` namespace.

   ```sh
   mcp-publisher login github
   ```

5. Publish the approved entry.

   ```sh
   mcp-publisher publish
   ```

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
