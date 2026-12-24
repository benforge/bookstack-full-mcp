# Release ZIP

This page tells maintainers how CI builds and tests the module ZIP.
It also tells how the team keeps the release candidate and how a reviewer replays the checks on its bytes.

## Build and checks

Each `BookStack host` job of `.github/workflows/bookstack.yml` builds the ZIP of its commit.
It uses the PHP version of the job (8.3, 8.4 or 8.5) and the locked dependencies of BookStack v26.12.1.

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
Thus the SHA-256 of a job can differ from the SHA-256 of the other jobs and of the kept candidate.
Compare the SHA-256 of a job only with the `Module ZIP:` line of the same job.

### Check the first run after a change of the workflow

On the first `push` run on `main` after the integration, check these points:

```sh
sha=<integrated commit SHA>
gh run list --workflow bookstack.yml --branch main --event push --commit "$sha" \
    --json databaseId,conclusion,headSha
run=<databaseId>
gh api "repos/{owner}/{repo}/actions/runs/$run/artifacts" --jq .total_count
gh api "repos/{owner}/{repo}/actions/caches" --jq .total_count
gh run view "$run" --json jobs --jq '.jobs[] | [.name, .conclusion] | @tsv'
gh run view "$run" --log | grep -E 'Module ZIP: |zip_sha256'
```

- The run has the `success` conclusion, and the three `BookStack host` jobs passed.
- The two `total_count` values are 0: the run keeps no artifact, and the repository has no cache.
- In each job, the `Module ZIP:` lines give the SHA-256 of `zip_sha256` in the `release.json` of the same job.
- The log has no ZIP content. It has only the evidence above, the Composer output and the test results.

## Keep the release candidate

A ZIP of a public run is not a release candidate, because no one can get it back.
The team keeps the candidate in a Paperclip location that only the team can open.
The location is given in the integration task, never in this repository.

1. On a clean checkout of the candidate commit, build the ZIP with the host of the checks:

   ```sh
   php scripts/build-release.php <bookstack-folder> <new output folder>
   (cd <new output folder> && sha256sum -c SHA256SUMS)
   ```

2. Run the installed checks on these bytes, without and with the route cache, then the data loss check:

   ```sh
   zip=<new output folder>/<ZIP name>
   export HTTP_TEST_MODULE_ZIP=$zip HTTP_TEST_MODULE_ZIP_SHA256=$(sha256sum "$zip" | cut -d' ' -f1)
   tests/Http/bin/run-installed.sh 0
   tests/Http/bin/run-installed.sh 1
   tests/Http/bin/run-installed.sh 0 -- tests/Http/bin/data-loss-mutation.sh
   sha256sum -c <new output folder>/SHA256SUMS
   ```

   The runner needs the environment of `tests/Http/bin/setup.sh`: the BookStack host and a test schema.

3. Check that the Paperclip location refuses a request without authentication.
   Then put the ZIP, `SHA256SUMS` and `release.json` there.
   `release.json` gives the Git SHA, the SHA-256 and the compressed and uncompressed sizes.

4. In the Paperclip task, give the internal link, the manifest and the commands to get the files back.
   If the SHA-256 of the CI jobs differs from the SHA-256 of the kept ZIP, give both and say which one is kept.

## Replay the checks on the kept candidate

Get the three files into a new empty folder with the commands of the Paperclip task. Then:

```sh
cd <new empty folder>
sha256sum -c SHA256SUMS
cat release.json
php <repository>/scripts/check-module-zip.php <ZIP name>
```

Compare `git_sha`, `zip_sha256`, `zip_bytes` and `uncompressed_bytes` with the Paperclip task.
Then run step 2 above from a checkout of `git_sha`, with `HTTP_TEST_MODULE_ZIP` set to the kept ZIP.
A new build is a new candidate, and it needs all the checks again.
