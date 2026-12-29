# Release ZIP

Use this page to build the module ZIP and replay its checks.

## Build and checks

Pull requests and pushes to `main` or a candidate branch start three `BookStack host` jobs.
Each runs with `locked` on one PHP version (8.3, 8.4 or 8.5).
These three jobs count toward the [nine required checks for `main`](../CONTRIBUTING.md#standalone-checks).
The other six are `Composer harness` on PHP 8.5 (`locked`, `lowest`, `latest`) and `MCP conformance` (`2025-06-18`, `2025-11-25`, `2026-07-28`).
On a push to `main`, the workflow can reuse a previous success on the same commit.

Nightly and manual runs of `.github/workflows/bookstack.yml` add a `latest` job for each PHP version.
To run all six host jobs, use the [GitHub CLI](https://cli.github.com/manual/gh_workflow_run).

```sh
gh workflow run bookstack.yml --ref BRANCH
```

Replace `BRANCH` with the branch name on GitHub.

- `locked` installs the exact lock file of BookStack v26.12.1 and compares it with the original.
- `latest` resolves the BookStack production dependencies on the PHP version of the job.
  It runs `composer audit --locked --no-dev --no-interaction` in the BookStack folder.
  An advisory in the resolved lock fails the job before the ZIP build.

If a `latest` host job fails only because of the BookStack dependency cooldown or advisories, no wait or fix is necessary.
Fix any incompatibility between the module and BookStack.

In a full run, each host job builds the ZIP of its commit with the same resolution as the host.

```sh
php scripts/build-release.php BOOKSTACK_FOLDER OUTPUT_FOLDER
```

Set `BOOKSTACK_FOLDER` to the installed BookStack folder and `OUTPUT_FOLDER` to a new output folder.
The script defaults to `locked`. Pass `latest` as the third argument to use the latest resolution for the ZIP.

The script refuses a Git working tree with changes.
It extracts the tracked files of the commit with `git archive` and builds the ZIP from this copy only.
Ignored and untracked files of the working tree never go into the ZIP.
The build scripts and `composer.json` also come from the commit.
`tests/Integration/release-provenance.py` checks this in a clone and in a detached worktree.
It compares the files of `src/`, `module/` and `LICENSE` in the ZIP with the files of the commit.

The script checks the ZIP with `scripts/check-module-zip.php`:

- The uncompressed size is the sum of the sizes of all entries, as the BookStack installer measures it.
  The script refuses more than 52,428,800 bytes (50 × 1024²), the limit of `php artisan bookstack:install-module`.
- All entries are in the `bookstack-full-mcp/` folder, with a valid `bookstack-module.json`.
- The ZIP has no `.env`, `auth.json` or `.git` entry, and no file that contains the path of the repository, the host or the output folder.

The output folder holds three files:

| File | Content |
| --- | --- |
| `bookstack-full-mcp-<version>.zip`, for example `bookstack-full-mcp-v0.3.0.zip` | The release ZIP. |
| `SHA256SUMS` | The SHA-256 of the ZIP, for `sha256sum -c SHA256SUMS`. |
| `release.json` | The module version, the full Git SHA, the BookStack version, the ZIP name, size and SHA-256, the number of files, the uncompressed size and the limit. |

The ZIP name has no Git SHA: `release.json` gives it.
The ZIP of the v0.2.0 release has the earlier name, `bookstack-full-mcp-v0.2.0-<Git SHA>.zip`.

The repository is public.
GitHub lets each account with read access download the artifacts of its runs.
CI keeps no artifact.
It keeps one type of cache only: the Composer archives of public packages.
GitHub deletes a cache entry after 7 days without access.
The section [Composer cache](#composer-cache) gives the full rule of the cache.
The ZIP stays in the temp folder of the runner that builds it, and the same job installs it.
Each job shows `release.json` in its log and in the run summary.
Its step outputs hold only the name and the SHA-256 of the ZIP.
`tests/Integration/bookstack-workflow.py` and `tests/Integration/composer-cache.py` check these rules.

Each job checks the ZIP with `sha256sum -c SHA256SUMS`.
`tests/Http/bin/setup.sh` refuses the ZIP if its SHA-256 is not the SHA-256 of the build of the job.
The job installs the ZIP with `php artisan bookstack:install-module`.
The HTTP checks run without and with the route cache.
`tests/Http/UpgradeTest.php` replaces the module with the same ZIP.
It reads a page through MCP before and after the replacement.
It checks that the settings, the encryption key and the grants stay, outside the module folder.
`tests/Http/bin/data-loss-mutation.sh` shows that this check fails when the module data is lost.

The ZIP holds only the paths and the contents of the built files.
`scripts/zip-folder.php` gives each entry the time 1980-01-01 00:00:00 UTC in all time zones, and the mode 0644, or 0755 if the owner can execute the file.
The output folder can be in a Git checkout: the build stops the Git search of Composer at the output folder.
For this limit, the build sets `GIT_CEILING_DIRECTORIES`, and Git reads this variable as a list separated by `:`.
Thus the script refuses an output folder whose real path holds `:`, for example a folder with a time in its name such as `2026-12-29T04:00:00`.
It stops before it writes a file.
Two builds of one commit with the same module packages give the same ZIP in each output folder that the script accepts.
`tests/Integration/release-provenance.py` builds the ZIP of one commit three times and checks that the three ZIPs are the same.
Two builds have different umasks and time zones, and the third build has its output folder in a Git checkout.
The same test checks that the script refuses an output folder with `:` in a Git checkout.

Composer resolves the module packages when the build runs, so a new version of a package can change the ZIP.
Thus the SHA-256 of a job can differ from the SHA-256 of another job or a local build.
Compare the SHA-256 of a job only with the `Module ZIP:` line of the same job.

### Composer cache

With the Composer cache, a job takes the package archives of the cache instead of downloading them from `codeload.github.com`, which can refuse a download with HTTP 429.
Composer still downloads the archives that are not in the cache.
CI follows the section [Cache Composer Dependencies](https://github.com/shivammathur/setup-php/blob/c91f2a269170e088f7ac26baf75b2ed61772ce8a/README.md#cache-composer-dependencies) of the setup-php README, with two differences:

- Each job that runs Composer in `bookstack.yml`, `composer.yml` and `conformance.yml` restores the folder that `composer config cache-files-dir` gives with `actions/cache/restore`, before the first Composer command that installs dependencies.
- Only a run on `refs/heads/main` that is not a `pull_request` saves this folder with `actions/cache/save`.
  The section [Best practices for using caches securely](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching#best-practices-for-using-caches-securely) of the Dependency caching reference gives the reason for this rule: anyone who can open a pull request can read the caches of the base branch, and GitHub does not sign or verify their contents.
  GitHub ignores case when it compares strings, section [Operators](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#operators) of the expressions reference.
  Thus `github.ref == 'refs/heads/main'` is also true for a branch `Main` or `MAIN`.
  A Bash step compares `GITHUB_REF` with `refs/heads/main`, with case, and the save runs only when they are equal.
  In [Bash](https://manpages.ubuntu.com/manpages/noble/en/man1/bash.1.html), section Compound Commands, `[[ ... == "..." ]]` compares a quoted pattern as a string, and with case unless the option `nocasematch` is set.

A cache that these workflows save never holds `vendor`, the ZIP, a file of the repository or a Composer configuration:

- Each job sets `COMPOSER_CACHE_DIR` to `~/.cache/composer`, out of the Composer home, `~/.composer`.
  setup-php writes `auth.json` with the token of the job in the Composer home, functions `set_composer_auth_helper` and `update_auth_json` of [`add_tools.sh`](https://github.com/shivammathur/setup-php/blob/c91f2a269170e088f7ac26baf75b2ed61772ce8a/src/scripts/tools/add_tools.sh).
- The restore step searches first for a cache with the primary key, and then for the most recent cache whose key starts with the restore key.
  It searches the current branch first, and then the default branch, `main`.
  The [Dependency caching reference](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching) tells this in its section [Cache key matching](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching#cache-key-matching), and gives the branches that a run can read in its section [Restrictions for accessing a cache](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching#restrictions-for-accessing-a-cache).
  Thus the restored cache can hold the archive of a package that the job does not install, for example after a package goes out of `composer.lock`.
  Just after the restore, `scripts/check-composer-cache.sh --list` writes the path and the SHA-256 of each restored file to the runner temp folder.
  Without a restored cache, the list is empty.
- On each branch, `scripts/check-composer-cache.sh` checks the folder in the step before the save.
  The check fails if the list is missing or unreadable.
  The check accepts a package archive if one of these two conditions is true:
  - A Composer install of the job, in the workspace or in the runner temp folder, installed the package of the archive.
    The archive `VENDOR/PACKAGE/SHA1.zip` is an archive of the package `VENDOR/PACKAGE`.
    The check reads the packages in the `vendor/composer/installed.json` file of each install.
  - The list of the restored files has the path and the SHA-256 of the archive.

  In the two cases, the archive must be a valid ZIP.
  [`unzip -t`](https://manpages.ubuntu.com/manpages/noble/en/man1/unzip.1.html) reads its structure, extracts each file in memory and compares its CRC.
  The check refuses the archive if `unzip -t` finds an error or a warning.
  In the two cases, the check also refuses a module ZIP and any other file than a package archive of Composer.
  It also refuses the folder if it is in the Composer home, in the workspace of the checkouts or in the runner temp folder.
  The save comes after the check, so each restored file passed the check in an earlier run on `main`.

The key holds the runner OS, the workflow, the job, each matrix value of the job, the BookStack commit and the hash of `composer.lock`.
The restore key is the start of the key: the runner OS, the workflow, the job and each matrix value.

A job that fails does not save.
The save step has no status check function, so it runs only if all the steps before it passed, section [Status check functions](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#status-check-functions) of the expressions reference.
[`actions/cache/save`](https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/saveImpl.ts) logs an existing key or a failure of the cache service, and the step passes.

`tests/Integration/composer-cache.py` and `tests/Integration/ci-triggers.py` check these rules.

### Check the first run after a change of the workflow

On the first `push` run on `main` after the integration, go to a clean clone of the GitHub repository, at the integrated commit.
Run `scripts/check-first-run.sh` after the end of the run.
The check is valid only if GitHub did not delete the caches of the run, section [Usage limits and eviction policy](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching#usage-limits-and-eviction-policy) of the Dependency caching reference.
The script needs a [GitHub CLI](https://cli.github.com/) session with read access to the logs and the caches of the GitHub Actions runs of the repository.
The REST API reference gives this access for [the run logs](https://docs.github.com/en/rest/actions/workflow-runs#download-workflow-run-logs) and [the caches](https://docs.github.com/en/rest/actions/cache#list-github-actions-caches-for-a-repository).
Check the session:

```sh
gh auth status --hostname github.com
```

The command gives the active account of `github.com`.
It exits with 1 when this account has an authentication problem, in the manual page [gh auth status](https://cli.github.com/manual/gh_auth_status).

Then run the script from the root of the clone, in Bash, with the GitHub CLI, OpenSSL and `sha256sum`:

```sh
scripts/check-first-run.sh
```

- The first line gives the ID and the attempt of the run.
- The second line is `success`, and the three `locked` BookStack host jobs passed.
- The artifact count is 0: the run keeps no artifact.
- For each ZIP build, compare the SHA-256 in `Module ZIP:` with `zip_sha256` in the same job’s `release.json`.
- The script ends with `The three keys are the expected keys.` and gives no `FAIL` line.

The exit code of the script covers only the keys.
After the end of the run, check the conclusion, the jobs, the artifacts and the ZIPs by hand, with the lines above.

For each of the three `locked` BookStack host jobs, the script computes the primary key that the checkout gives:
the key of the restore step in `.github/workflows/bookstack.yml`, with the runner OS `Linux`, the PHP version and the resolution of the job, and the hash of `composer.lock`.
This key holds the prefix and the BookStack commit of the workflow.
The script accepts this key for a job if one of these two conditions is true:

- The save step of the job saved the key.
  The log of the job has the line `Cache saved with key:` with this key.
  [`actions/cache/save`](https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/saveImpl.ts#L65-L74) logs this line only when `saveCache` gives a cache ID.
  When the key exists already, the job logs no such line.
- The restore step of the job restored exactly this key.
  The log of the job has the line `Cache restored from key:` with this key.
  [`actions/cache/restore`](https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/restoreImpl.ts#L80-L84) logs this line with the key of the restored cache.

In the two cases, the caches of the ref `refs/heads/main` must have the key.
A `Cache saved with key:` line with another key makes the script fail.
Without a `Cache saved with key:` line, a `Cache restored from key:` line with another key makes the script fail.
A `FAIL` line gives the job and the expected key.
`gh` replaces `{owner}` and `{repo}` with the repository of the current folder, in the manual page [gh api](https://cli.github.com/manual/gh_api).
The script runs `gh` from the root of its checkout.

`hashFiles` gives one SHA-256 hash for the set of files that its pattern finds, section [hashFiles](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#hashfiles) of the expressions reference.
This section tells that `hashFiles` calculates the SHA-256 of each file, and then the final SHA-256 from these hashes.
The [code of `hashFiles`](https://github.com/actions/runner/blob/2c08e0f25a4a47d58d3b7a04f70bb13cd84861e6/src/Misc/expressionFunc/hashFiles/src/hashFiles.ts) of the runner adds the binary SHA-256 of each file to the final SHA-256.
Thus, for the one file `composer.lock`, the hash is the SHA-256 of the binary SHA-256 of the file.
`runner.os` is `Linux` on an Ubuntu runner, section [runner context](https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#runner-context) of the contexts reference.

## Replay the checks on a ZIP

Put the ZIP, `SHA256SUMS` and `release.json` in a folder outside the checkout.
Make a clean checkout at the `git_sha` in the manifest.
Run the replay script of this checkout in Bash:

```sh
CHECKOUT_FOLDER/scripts/replay-release-zip.sh ZIP_FOLDER EXPECTED_GIT_SHA EXPECTED_ZIP_SHA256
```

- `CHECKOUT_FOLDER` is the folder of the clean checkout.
- `ZIP_FOLDER` is the folder of the three files.
- `EXPECTED_GIT_SHA` and `EXPECTED_ZIP_SHA256` are the expected values from the build.

The script refuses another Git SHA, a checkout with changes and another ZIP before the suites.
It runs the suites of the checkout on the absolute path of the ZIP.
`tests/Http/bin/setup.sh` refuses the ZIP if its SHA-256 is not the SHA-256 of the checked manifest.
The two `sha256sum -c SHA256SUMS` checks run in the folder of the ZIP, before and after the suites.
The runner needs the environment of `tests/Http/bin/setup.sh`: the BookStack host and a test schema.
`tests/Integration/release-replay.py` checks the script.

Run the checks again after each build.
