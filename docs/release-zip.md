# Release ZIP

Use this page to build the module ZIP and replay its checks.

## Build and checks

Each `BookStack host` job of `.github/workflows/bookstack.yml` builds the ZIP of its commit.
The workflow runs six jobs. Each PHP version (8.3, 8.4 and 8.5) runs with both dependency resolutions:

- `locked` installs the exact lock file of BookStack v26.12.1 and compares it with the original.
- `latest` resolves the BookStack production dependencies on the PHP version of the job.
  It runs `composer audit --locked --no-dev --no-interaction` in the BookStack folder.
  An advisory in the resolved lock fails the job before the ZIP build.
  The nightly run also checks for new advisories.

Each job uses the same resolution for the host and the ZIP.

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
| `bookstack-full-mcp-<version>-<Git SHA>.zip` | The release ZIP. |
| `SHA256SUMS` | The SHA-256 of the ZIP, for `sha256sum -c SHA256SUMS`. |
| `release.json` | The module version, the Git SHA, the BookStack version, the ZIP name, size and SHA-256, the number of files, the uncompressed size and the limit. |

The repository is public.
GitHub lets each account with read access download the artifacts of its runs.
CI keeps no artifact.
It keeps one type of cache only: the Composer archives of public packages, written from `main` only.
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

Each build is a different ZIP.
The ZIP holds the file times of the build, and Composer resolves the module packages when the build runs.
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
Run the block after the end of the run.
The check is valid only if GitHub did not delete the caches of the run, section [Usage limits and eviction policy](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching#usage-limits-and-eviction-policy) of the Dependency caching reference.
The block below needs a [GitHub CLI](https://cli.github.com/) session with read access to the logs and the caches of the GitHub Actions runs of the repository.
The REST API reference gives this access for [the run logs](https://docs.github.com/en/rest/actions/workflow-runs#download-workflow-run-logs) and [the caches](https://docs.github.com/en/rest/actions/cache#list-github-actions-caches-for-a-repository).
Check the session:

```sh
gh auth status --hostname github.com
```

The command gives the active account of `github.com`.
It exits with 1 when this account has an authentication problem, in the manual page [gh auth status](https://cli.github.com/manual/gh_auth_status).

Then run this block in Bash, with the GitHub CLI, OpenSSL and `sha256sum`:

```sh
sha=$(git rev-parse HEAD)
run=$(gh run list --workflow bookstack.yml --branch main --event push --commit "$sha" \
    --json databaseId --jq '.[0].databaseId')
gh run view "$run" --json databaseId,attempt --jq '"Run \(.databaseId), attempt \(.attempt)"'
gh run view "$run" --json conclusion --jq .conclusion
gh run view "$run" --json jobs --jq '.jobs[] | [.name, .conclusion] | @tsv'
gh api "repos/{owner}/{repo}/actions/runs/$run/artifacts" --jq .total_count
log=$(gh run view "$run" --log)
grep -E 'Module ZIP: |zip_sha256' <<< "$log"
caches=$(gh api --paginate "repos/{owner}/{repo}/actions/caches" --jq '.actions_caches[] | [.ref, .key] | @tsv')
template=$(sed -n 's/^ *key: \(.*hashFiles.*\)$/\1/p' .github/workflows/bookstack.yml)
lock=$(openssl dgst -sha256 -binary composer.lock | sha256sum | cut -d ' ' -f 1)
failed=0
for php in 8.3 8.4 8.5; do
    for resolution in locked latest; do
        job="BookStack host (PHP $php, $resolution)"
        key=${template//'${{ runner.os }}'/Linux}
        key=${key//'${{ matrix.php }}'/$php}
        key=${key//'${{ matrix.resolution }}'/$resolution}
        key=${key//"\${{ hashFiles('bookstack-full-mcp/composer.lock') }}"/$lock}
        echo "$job: expected key $key"
        lines=$(awk -F '\t' -v job="$job" '$1 == job' <<< "$log")
        saved=$(sed -n 's/.*Cache saved with key: //p' <<< "$lines")
        restored=$(sed -n 's/.*Cache restored from key: //p' <<< "$lines")
        if [[ -n "$saved" && "$saved" != "$key" ]]; then
            echo "FAIL $job: the saved key '$saved' is not the expected key $key." >&2
            failed=1
        elif [[ -z "$saved" && "$restored" != "$key" ]]; then
            echo "FAIL $job: no saved key, and the restored key '$restored' is not the expected key $key." >&2
            failed=1
        fi
        if ! grep -qxF "refs/heads/main"$'\t'"$key" <<< "$caches"; then
            echo "FAIL $job: refs/heads/main has no cache with the expected key $key." >&2
            failed=1
        fi
    done
done
[[ $failed -eq 0 ]] && echo "The six keys are the expected keys."
```

- The first line gives the ID and the attempt of the run.
- The second line is `success`, and the six `BookStack host` jobs passed.
- The `total_count` value is 0: the run keeps no artifact.
- In each job, compare the SHA-256 of the `Module ZIP:` line with the `zip_sha256` value of the `release.json` of the same job.
- The block ends with `The six keys are the expected keys.` and gives no `FAIL` line.

The exit code of the block covers only the keys.
After the end of the run, check the conclusion, the jobs, the artifacts and the ZIPs by hand, with the lines above.

For each of the six `BookStack host` jobs, the block computes the primary key that the checkout gives:
the key of the restore step in `.github/workflows/bookstack.yml`, with the runner OS `Linux`, the PHP version and the resolution of the job, and the hash of `composer.lock`.
This key holds the prefix and the BookStack commit of the workflow.
The block accepts this key for a job if one of these two conditions is true:

- The save step of the job saved the key.
  The log of the job has the line `Cache saved with key:` with this key.
  [`actions/cache/save`](https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/saveImpl.ts#L65-L74) logs this line only when `saveCache` gives a cache ID.
  When the key exists already, the job logs no such line.
- The restore step of the job restored exactly this key.
  The log of the job has the line `Cache restored from key:` with this key.
  [`actions/cache/restore`](https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/restoreImpl.ts#L80-L84) logs this line with the key of the restored cache.

In the two cases, the caches of the ref `refs/heads/main` must have the key.
A `Cache saved with key:` line with another key makes the block fail.
Without a `Cache saved with key:` line, a `Cache restored from key:` line with another key makes the block fail.
A `FAIL` line gives the job and the expected key.
`gh` replaces `{owner}` and `{repo}` with the repository of the current folder, in the manual page [gh api](https://cli.github.com/manual/gh_api).

`hashFiles` gives one SHA-256 hash for the set of files that its pattern finds, section [hashFiles](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#hashfiles) of the expressions reference.
This section tells that `hashFiles` calculates the SHA-256 of each file, and then the final SHA-256 from these hashes.
The [code of `hashFiles`](https://github.com/actions/runner/blob/2c08e0f25a4a47d58d3b7a04f70bb13cd84861e6/src/Misc/expressionFunc/hashFiles/src/hashFiles.ts) of the runner adds the binary SHA-256 of each file to the final SHA-256.
Thus, for the one file `composer.lock`, the hash is the SHA-256 of the binary SHA-256 of the file.
`runner.os` is `Linux` on an Ubuntu runner, section [runner context](https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#runner-context) of the contexts reference.

## Replay the checks on a ZIP

Put the ZIP, `SHA256SUMS` and `release.json` in a folder outside the checkout.
Make a clean checkout at the `git_sha` in the manifest.
Set the four parameters in the block, then run it in Bash.

- `checkout` is the folder of the clean checkout.
- `kept` is the folder of the three files.
- `git_sha` and `zip_sha256` are the expected values from the build.

```sh
(
set -euo pipefail
checkout=CHECKOUT_FOLDER
kept=ZIP_FOLDER
git_sha=EXPECTED_GIT_SHA
zip_sha256=EXPECTED_ZIP_SHA256

checkout=$(cd "$checkout" && pwd -P)
kept=$(cd "$kept" && pwd -P)
fail() { echo "Refused: $*" >&2; exit 1; }
[ "$(git -C "$checkout" rev-parse HEAD)" = "$git_sha" ] || fail "the checkout is not at $git_sha."
[ -z "$(git -C "$checkout" status --porcelain)" ] || fail "the checkout has changes."

cd "$kept"
sha256sum -c SHA256SUMS
[ "$(wc -l < SHA256SUMS)" -eq 1 ] || fail "SHA256SUMS must list one file."
read -r sum name < SHA256SUMS
[ "$sum" = "$zip_sha256" ] || fail "the ZIP does not match the expected SHA-256 $zip_sha256."
[ "$name" = "${name##*/}" ] || fail "the ZIP must be in the folder of SHA256SUMS."
zip=$kept/$name
manifest=$(php -r '$r = json_decode(file_get_contents("release.json"), true, 512, JSON_THROW_ON_ERROR);
    echo $r["git_sha"], " ", $r["zip"], " ", $r["zip_sha256"];')
[ "$manifest" = "$git_sha $name $sum" ] || fail "release.json does not match: $manifest."
cat release.json
php "$checkout/scripts/check-module-zip.php" "$zip"

suite=(env "HTTP_TEST_MODULE_ZIP=$zip" "HTTP_TEST_MODULE_ZIP_SHA256=$sum"
    "$checkout/tests/Http/bin/run-installed.sh")
"${suite[@]}" 0
"${suite[@]}" 1
"${suite[@]}" 0 -- tests/Http/bin/data-loss-mutation.sh
sha256sum -c SHA256SUMS
echo "Replay passed on $zip ($sum)."
)
```

The block runs in a subshell, so a refusal does not close your shell.
It refuses another Git SHA, a checkout with changes and another ZIP before the suites.
It runs the suites of the checkout on the absolute path of the ZIP.
`tests/Http/bin/setup.sh` refuses the ZIP if its SHA-256 is not the SHA-256 of the checked manifest.
The two `sha256sum -c SHA256SUMS` checks run in the folder of the ZIP, before and after the suites.
The runner needs the environment of `tests/Http/bin/setup.sh`: the BookStack host and a test schema.

Run the checks again after each build.
