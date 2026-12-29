#!/usr/bin/env bash
# Find a successful run of this workflow for a push to main or a manual mutation run.
set -euo pipefail

reuse=false
shopt -u nocasematch
if [[ "$GITHUB_EVENT_NAME" == push && "$GITHUB_REF" == refs/heads/main ||
      "$GITHUB_EVENT_NAME" == workflow_dispatch ]]; then
    workflow_path=${GITHUB_WORKFLOW_REF%%@*}
    workflow=${workflow_path##*/}
    url="$GITHUB_API_URL/repos/$GITHUB_REPOSITORY/actions/workflows/$workflow/runs"
    # The workflow endpoint limits the search to this workflow. The SHA and status
    # filters also keep the current run and unrelated commits out of the results.
    # Wait for the push to pass before you start a manual mutation run.
    # https://docs.github.com/en/rest/actions/workflow-runs#list-workflow-runs-for-a-workflow
    if answer=$(curl --fail --silent --show-error --max-time 10 --get \
        --header "Authorization: Bearer $GH_TOKEN" \
        --header 'Accept: application/vnd.github+json' \
        --data-urlencode "head_sha=$GITHUB_SHA" --data-urlencode status=success \
        --data-urlencode per_page=100 "$url" |
        python3 -c '
import json
import os
import sys

runs = json.load(sys.stdin)["workflow_runs"]
events = ("push",) if os.environ["GITHUB_EVENT_NAME"] == "workflow_dispatch" else ("push", "pull_request")
print(str(any(
    run["head_sha"] == os.environ["GITHUB_SHA"]
    and run["conclusion"] == "success"
    and run["event"] in events
    and run["id"] != int(os.environ["GITHUB_RUN_ID"])
    for run in runs
)).lower())
'); then
        reuse=$answer
    else
        echo '::warning::Could not check previous workflow runs. Run all checks.' >&2
    fi
fi
printf 'reuse=%s\n' "$reuse" >> "$GITHUB_OUTPUT"
