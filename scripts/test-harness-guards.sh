#!/usr/bin/env bash
# Run the small guard probes in private directories.
set -euo pipefail

work=$(mktemp -d "$HTTP_TEST_WORK/harness-guards.XXXXXX")
trap 'find "$work" -depth -delete' EXIT
export TMPDIR="$work"
for check in marker-harness source-bounds coverage-harness check-policy harness-lock; do
    bash "tests/Integration/$check.sh"
done
python3 tests/Integration/coverage-http.py
