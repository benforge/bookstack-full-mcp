#!/usr/bin/env bash
# Run in a disposable copy of the repository after composer install.
set -euo pipefail

probe=src/HarnessProbe.php
config=phpinsights.php
if [[ -e "$probe" ]]; then
    echo "$probe already exists." >&2
    exit 2
fi

work=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/php-harness.XXXXXX")
if [[ -f "$config" ]]; then
    cp "$config" "$work/config"
fi
cleanup() {
    rm -f "$probe"
    if [[ -f "$work/config" ]]; then
        mv "$work/config" "$config"
    else
        rm -f "$config"
    fi
    rm -r "$work"
}
trap cleanup EXIT

failures=0
expect_rejection() {
    local diagnostic=$1
    shift
    local status=0
    "$@" > "$work/output" 2>&1 || status=$?
    if [[ "$status" -ne 0 ]] && grep -Fq "$diagnostic" "$work/output"; then
        printf 'Detected %s (exit %s)\n' "$diagnostic" "$status"
    else
        printf 'Expected %s (exit %s)\n' "$diagnostic" "$status" >&2
        tail -40 "$work/output" >&2
        failures=1
    fi
}

cat > "$probe" <<'PHP'
<?php

declare(strict_types=1);

namespace BookStackFullMcp;

final class HarnessProbe
{
    public function name(): mixed
    {
        return env('APP_NAME', 'BookStack');
    }
}
PHP
expect_rejection larastan.noEnvCallsOutsideOfConfig composer analyse -- --error-format=json

cat > "$probe" <<'PHP'
<?php

declare(strict_types=1);

namespace BookStackFullMcp;

use Illuminate\Http\RedirectResponse;

final class HarnessProbe
{
    public function redirectHome(): RedirectResponse
    {
        return redirect()->route('home');
    }
}
PHP
expect_rejection RedirectRouteToToRouteHelperRector composer rector -- "$probe"

cat > "$probe" <<'PHP'
<?php

declare(strict_types=1);

namespace BookStackFullMcp;

final class HarnessProbe
{
    public function show(): void
    {
        var_dump('fixture');
    }

    /** @param list<string> $labels */
    public function reorder(array $labels): void
    {
        shuffle($labels);
    }
}
PHP
expect_rejection 'var_dump' composer test -- --filter='PHP preset'
expect_rejection 'shuffle' composer test -- --filter='Security preset'
rm "$probe"

cat > "$config" <<'PHP'
<?php

return ['requirements' => ['min-quality' => 100]];
PHP
expect_rejection 'The code quality score is too low' composer insights

exit "$failures"
