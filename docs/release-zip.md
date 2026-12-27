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
GitHub lets each account with read access download the artifacts of its runs, so CI keeps no artifact and no cache.
The ZIP stays in the temp folder of the runner that builds it, and the same job installs it.
Each job shows `release.json` in its log and in the run summary.
Its step outputs hold only the name and the SHA-256 of the ZIP.
`tests/Integration/bookstack-workflow.py` checks these rules.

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
