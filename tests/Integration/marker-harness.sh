#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

work=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/marker-harness.XXXXXX")
trap 'find "$work" -depth -delete' EXIT
mkdir -p "$work/.github/workflows" "$work/src" "$work/tests"
cat > "$work/src/Words.php" <<'PHP'
<?php

return ['@phpstan-ignore', '@file_get_contents', 'markTestSkipped', 'continue-on-error: true'];
PHP

cat > "$work/phpinsights.php" <<'PHP'
<?php

return [
    'requirements' => [
        'min-quality' => 82,
        'min-complexity' => 83,
        'min-architecture' => 94,
        'min-style' => 87,
    ],
];
PHP

expect_result() {
    local expected=$1 status=0
    composer markers -- "$work" > "$work/output" 2>&1 || status=$?
    if [[ -z "$expected" && "$status" -eq 0 ]]; then
        echo 'The check accepted words in PHP test data.'
    elif [[ -n "$expected" && "$status" -eq 1 ]] && grep -Fq "$expected" "$work/output"; then
        printf 'The check rejected "%s" (exit %s).\n' "$expected" "$status"
    else
        printf 'Unexpected result for "%s" (exit %s).\n' "${expected:-PHP test data}" "$status" >&2
        cat "$work/output" >&2
        return 1
    fi
}

witness() {
    local file=$1 content=$2 diagnostic=$3
    printf '%s\n' "$content" > "$work/$file"
    expect_result "$diagnostic"
    unlink "$work/$file"
}

expect_result ''
witness src/Ignore.php '<?php /* @phpstan-ignore argument.type */' 'analysis suppression'
witness src/Operator.php '<?php @file_get_contents("fixture");' 'PHP error suppression'
witness tests/Skip.php '<?php it("fixture")->skip();' 'skipped test'
witness phpstan-baseline.neon 'parameters: {}' 'analysis baseline'
witness phpstan.neon $'parameters:\n    excludePaths:\n        - tests/Http/bin' 'targeted analysis exclusion'
witness .github/workflows/sample.yml $'jobs:\n  example:\n    continue-on-error: true' 'tolerated CI failure'
witness .github/workflows/sample.yml $'jobs:\n  example:\n    steps:\n      - run: echo sample # zizmor: ignore[adhoc-packages]' 'analysis suppression'
sed -i 's/min-quality.*82/min-quality\x27 => 81/' "$work/phpinsights.php"
expect_result 'min-quality is below 82'
