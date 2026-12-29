#!/usr/bin/env bash
# Start and supervise the BookStack instances for both route cache modes.
set -euo pipefail

reports=$1
pest_php=$2
processes=$3
source "$(dirname "${BASH_SOURCE[0]}")/bench-workers.sh"

cleanup() {
    local status=$?
    trap - EXIT INT TERM HUP
    bench_stop || status=1
    exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# All workers install the same archive into separate copies of BookStack.
if [[ -z "${HTTP_TEST_MODULE_ZIP:-}" ]]; then
    "$BSFM_COVERAGE_PHP" scripts/build-module.php "$HTTP_TEST_BOOKSTACK" "$reports/build/bookstack-full-mcp"
    export HTTP_TEST_MODULE_ZIP="$reports/bookstack-full-mcp.zip"
    "$BSFM_COVERAGE_PHP" scripts/zip-folder.php "$reports/build/bookstack-full-mcp" "$HTTP_TEST_MODULE_ZIP"
fi

bench_start_workers '0 1' "$reports/http-@MODE@"
bench_wait_workers '0 1'

# Each Pest worker of pest-plugin-mutate 5.0.2 tests is_dir() on this folder,
# then calls mkdir() (src/Cache/FileStore.php). Two workers that start together
# can both find it missing, and the second gets "mkdir(): File exists".
mkdir -p vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache

echo "Starting both HTTP modes with $processes Pest workers per mode."
for mode in 0 1; do
    (
        export HTTP_TEST_ROUTE_CACHE=$mode HTTP_TEST_FIXTURES_DIR="$reports/fixtures-$mode"
        export TMPDIR="$reports/tmp-$mode" BSFM_HTTP_COVERAGE="$reports/http-$mode"
        export PATH="$reports/bin:$PATH"
        # BookStack CLI calls must use the database in the worker's .env.
        unset DB_DATABASE
        TIMEFORMAT="HTTP mode $mode: %R s (Pest)"
        time "$pest_php" vendor/bin/pest -c phpunit.http.xml --parallel "--processes=$processes" \
            --do-not-record-test-run-history --colors=never
    ) >"$reports/pest-$mode.log" 2>&1 &
    suites+=("$!")
done

status=0
for mode in 0 1; do
    suite_status=0
    wait "${suites[mode]}" || suite_status=$?
    printf '\nHTTP mode %s\n' "$mode"
    cat "$reports/pest-$mode.log"
    if (( suite_status != 0 )); then
        status=$suite_status
        # A server that stopped during the suite shows why only in its worker log.
        for ((worker = 1; worker <= processes; worker++)); do
            printf '\nLog of worker %s in HTTP mode %s\n' "$worker" "$mode" >&2
            cat "${worker_logs[mode * processes + worker - 1]}" >&2
        done
    fi
done
suites=()
exit "$status"
