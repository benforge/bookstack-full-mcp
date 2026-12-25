#!/usr/bin/env bash
# Check that the real-host tests and real streams replace the recording doubles.
set -euo pipefail

status=0
for name in RecordingBookStackGateway RecordingStream; do
    if [[ -e "tests/Doubles/$name.php" ]] || grep -rqF --include='*.php' "$name" tests; then
        printf 'The tests still use %s.\n' "$name" >&2
        status=1
    fi
done
exit "$status"
