#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

output=$(mktemp "${TMPDIR:?Set TMPDIR to a private directory on disk}/http-harness.XXXXXX")
trap 'rm -f "$output"' EXIT

status=0
env -u DB_DATABASE composer check > "$output" 2>&1 || status=$?
if [[ "$status" -ne 2 ]] || ! grep -Fxq 'DB_DATABASE is not set.' "$output"; then
    printf 'Expected composer check to reject a missing DB_DATABASE (exit 2), got %s.\n' "$status" >&2
    tail -25 "$output" >&2
    exit 1
fi

printf 'composer check rejected a missing DB_DATABASE (exit %s).\n' "$status"
