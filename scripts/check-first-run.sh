#!/usr/bin/env bash
# Check the Composer cache keys of the first push run of bookstack.yml on main for the commit of this checkout.
# Run it after the end of the run, in a clean clone of the GitHub repository, with a GitHub CLI session that can read
# the logs and the caches of the runs.
# The exit code covers only the keys. The script also shows the run, its conclusion, its jobs, its artifact count and
# the ZIP lines of its log, for a check by hand.
#
# For each locked BookStack host job, the expected key is the key of the restore step of bookstack.yml, with the runner OS
# Linux, the PHP version and the resolution of the job, and the hash of composer.lock.
# The script accepts this key for a job if one of these two conditions is true, and the caches of refs/heads/main
# have the key:
# - The log of the job has "Cache saved with key:" with this key. actions/cache/save logs this line only when
#   saveCache gives a cache ID, so not for an existing key:
#   https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/saveImpl.ts#L65-L74
# - The log of the job has "Cache restored from key:" with this key:
#   https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/restoreImpl.ts#L80-L84
#
# For one file, hashFiles gives the SHA-256 of the binary SHA-256 of the file:
# https://github.com/actions/runner/blob/2c08e0f25a4a47d58d3b7a04f70bb13cd84861e6/src/Misc/expressionFunc/hashFiles/src/hashFiles.ts
# gh replaces {owner} and {repo} with the repository of the current folder: https://cli.github.com/manual/gh_api

cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 2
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
commit=$(python3 -c 'import json; print(json.load(open("tests/Fixtures/bookstack-api.json"))["commit"])') || exit 2
template=${template//'${{ steps.bookstack.outputs.commit }}'/$commit}
failed=0
for php in 8.3 8.4 8.5; do
    job="BookStack host (PHP $php, locked)"
    key=${template//'${{ runner.os }}'/Linux}
    key=${key//'${{ matrix.php }}'/$php}
    key=${key//'${{ matrix.resolution }}'/locked}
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
[[ $failed -eq 0 ]] || exit 1
echo "The three keys are the expected keys."
