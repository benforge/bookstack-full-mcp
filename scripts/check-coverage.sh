#!/usr/bin/env bash
# Run the unit suite and both installed HTTP suites, then check their line union.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/harness-lock.sh" "$@"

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

processes=${HTTP_TEST_PROCESSES:-1}
case "$processes" in
    1 | 2) ;;
    *) echo 'Set HTTP_TEST_PROCESSES to 1 or 2 workers per mode.' >&2; exit 2 ;;
esac

umask 077
reports=$(mktemp -d "$HTTP_TEST_WORK/bsfm-coverage.XXXXXX")
trap 'find "$reports" -depth -delete' EXIT
reports=$(cd "$reports" && pwd -P)
mkdir "$reports/bin"
ln -s "$PWD/scripts/coverage-php.sh" "$reports/bin/php"
export BSFM_COVERAGE_COLLECTOR="$PWD/scripts/collect-http-coverage.php"

mkdir "$reports/unit-tmp"
# In run 52454548881 (attempt 1, locked), Pest took 10.54 s for the unit suite with coverage.
TMPDIR="$reports/unit-tmp" timeout --kill-after=20s 445s "$pest_php" -d pcov.enabled=1 vendor/bin/pest \
    --parallel "--processes=$((2 * processes))" --coverage-clover "$reports/unit.xml"

TIMEFORMAT='HTTP modes, including setup and cleanup: %R s'
# CONTRIBUTING.md, section Time limits of both HTTP modes, gives the reason and the measures of this limit.
time timeout --kill-after=20s 1050s scripts/run-parallel.sh "$reports" "$pest_php" "$processes"

"$pest_php" scripts/check-line-coverage.php "$reports"
