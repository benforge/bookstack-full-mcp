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

final class AnalysisProbe
{
    public string $sample = 'sample';
}
PHP

expect_rejection larastan.noEnvCallsOutsideOfConfig composer analyse -- --error-format=json
expect_rejection RedirectRouteToToRouteHelperRector composer rector
# Insights reports each finding, and uses the aggregate score as its exit status.
status=0
composer insights -- --format=json > "$work/output" 2>&1 || status=$?
if grep -Fq -e '"file":"scripts\/AnalysisProbe.php"' -e '"file":"scripts/AnalysisProbe.php"' "$work/output"; then
    printf 'Insights detected scripts/AnalysisProbe.php (exit %s).\n' "$status"
else
    printf 'Insights missed scripts/AnalysisProbe.php (exit %s).\n' "$status" >&2
    failures=1
fi
exit "$failures"
