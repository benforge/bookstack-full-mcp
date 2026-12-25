#!/usr/bin/env bash
# Run the unit suite and both installed HTTP suites, then check their line union.
set -euo pipefail

scripts/check-http.sh
export BSFM_COVERAGE_PHP
BSFM_COVERAGE_PHP=$(command -v php)
pest_php=${HTTP_TEST_PEST_PHP:-$BSFM_COVERAGE_PHP}

for binary in "$BSFM_COVERAGE_PHP" "$pest_php"; do
    if ! "$binary" -r 'exit(extension_loaded("pcov") ? 0 : 1);'; then
        echo 'Enable PCOV on the PHP executables that run Pest and BookStack.' >&2
        exit 2
    fi
done

umask 077
reports=$(mktemp -d "$HTTP_TEST_WORK/bsfm-coverage.XXXXXX")
trap 'find "$reports" -depth -delete' EXIT
reports=$(cd "$reports" && pwd -P)
mkdir "$reports/bin"
ln -s "$PWD/scripts/coverage-php.sh" "$reports/bin/php"
export BSFM_COVERAGE_COLLECTOR="$PWD/scripts/collect-http-coverage.php"

timeout --kill-after=20s 445s "$pest_php" -d pcov.enabled=1 vendor/bin/pest --coverage-clover "$reports/unit.xml"

for mode in 0 1; do
    mkdir "$reports/http-$mode"
    PATH="$reports/bin:$PATH" BSFM_HTTP_COVERAGE="$reports/http-$mode" HTTP_TEST_PEST_PHP="$pest_php" \
        timeout --kill-after=20s 445s tests/Http/bin/run-installed.sh "$mode"
done

"$pest_php" scripts/check-line-coverage.php "$reports"
