#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

probe=scripts/AnalysisProbe.php
if [[ -e "$probe" ]]; then
    echo "$probe already exists." >&2
    exit 2
fi
work=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/script-analysis.XXXXXX")
trap 'rm -f -- "$probe"; find "$work" -depth -delete' EXIT
failures=0

expect_rejection() {
    local diagnostic=$1
    shift
    local status=0
    "$@" > "$work/output" 2>&1 || status=$?
    if [[ "$status" -eq 0 ]] || ! grep -Fq "$diagnostic" "$work/output"; then
        printf 'Expected "%s" (exit %s).\n' "$diagnostic" "$status" >&2
        failures=1
    else
        printf 'Detected "%s" (exit %s).\n' "$diagnostic" "$status"
    fi
}

cat > "$probe" <<'PHP'
<?php

declare(strict_types=1);

namespace BookStackFullMcp\HarnessProbe;

function name(): string
{
    return env('APP_NAME', 'BookStack');
}

function home(): \Illuminate\Http\RedirectResponse
{
    return redirect()->route('home');
}

function dumpSample(): void
{
    var_dump('sample');
}
PHP

expect_rejection larastan.noEnvCallsOutsideOfConfig composer analyse -- --error-format=json
expect_rejection RedirectRouteToToRouteHelperRector composer rector
expect_rejection 'scripts/AnalysisProbe.php' composer insights
exit "$failures"
