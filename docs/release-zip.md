# Release ZIP

This page tells maintainers how CI builds and tests the module ZIP.
It also tells how to get the exact tested ZIP back without a new build.

## Build and checks

The `Release ZIP` job of `.github/workflows/bookstack.yml` builds the ZIP once for each run.
It uses PHP 8.3 and the locked dependencies of BookStack v26.12.1.

```sh
php scripts/build-release.php <bookstack-folder> <output-folder>
```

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

The job shows `release.json` in its log and in the run summary.
It keeps the three files as the artifact `bookstack-full-mcp-<version>-<Git SHA>` for 90 days.

Each `BookStack host` job downloads this artifact.
`tests/Http/bin/setup.sh` refuses the ZIP if its SHA-256 is not the SHA-256 of the release job.
The jobs install the ZIP with `php artisan bookstack:install-module` on PHP 8.3, 8.4 and 8.5.
The HTTP checks run without and with the route cache.
`tests/Http/UpgradeTest.php` replaces the module with the same ZIP.
It reads a page through MCP before and after the replacement.
It checks that the settings, the encryption key and the grants stay, outside the module folder.
`tests/Http/bin/data-loss-mutation.sh` shows that this check fails when the module data is lost.

## Get the tested ZIP back

Use the run of the `push` event on `main` for the integrated commit.
In a pull request run, the Git SHA is the SHA of the merge commit that GitHub makes for the test.

```sh
sha=<integrated commit SHA>
gh run list --workflow bookstack.yml --branch main --event push --commit "$sha" \
    --json databaseId,conclusion,headSha
gh run download <databaseId> --name "bookstack-full-mcp-<version>-$sha" --dir <new empty folder>
cd <new empty folder>
sha256sum -c SHA256SUMS
cat release.json
```

Use only a run with the `success` conclusion.
Compare `git_sha`, `zip_sha256` and `zip_bytes` in `release.json` with the evidence of the integration.
After 90 days, GitHub deletes the artifact. A new build is a new candidate, and it needs the checks again.
