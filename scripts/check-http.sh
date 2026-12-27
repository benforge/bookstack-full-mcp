#!/usr/bin/env bash
# Check the disposable host and database settings before Composer runs the harness.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/harness-lock.sh" "$@"

php scripts/check-policy.php

for variable in DB_DATABASE DB_USERNAME DB_PASSWORD HTTP_TEST_BOOKSTACK HTTP_TEST_WORK; do
    if [[ -z "${!variable:-}" ]]; then
        printf '%s is not set.\n' "$variable" >&2
        exit 2
    fi
done
if [[ ! -f "$HTTP_TEST_BOOKSTACK/vendor/autoload.php" ]]; then
    echo 'Install the BookStack production dependencies before running composer check.' >&2
    exit 2
fi
if [[ ! -d "$HTTP_TEST_WORK" || ! -w "$HTTP_TEST_WORK" ]]; then
    echo 'Set HTTP_TEST_WORK to a writable private directory.' >&2
    exit 2
fi
