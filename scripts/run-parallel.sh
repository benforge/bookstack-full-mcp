#!/usr/bin/env bash
# Start and supervise the BookStack instances for both route cache modes.
set -euo pipefail

reports=$1
pest_php=$2
processes=$3
stop="$reports/stop"
declare -a workers=() worker_logs=() suites=()

cleanup() {
    local status=$?
    trap - EXIT INT TERM HUP
    touch "$stop"
    if (( ${#suites[@]} != 0 )); then
        local pid
        for pid in $(jobs -pr); do
            if [[ " ${suites[*]} " == *" $pid "* ]]; then
                kill -TERM "$pid" 2>/dev/null || true
            fi
        done
        wait "${suites[@]}" || true
    fi
    local worker
    for worker in "${!workers[@]}"; do
        if ! wait "${workers[worker]}"; then
            cat "${worker_logs[worker]}" >&2
            status=1
        fi
    done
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

for mode in 0 1; do
    mkdir -p "$reports/http-$mode" "$reports/fixtures-$mode" "$reports/tmp-$mode"
    for ((worker = 1; worker <= processes; worker++)); do
        log="$reports/bench-$mode-$worker.log"
        BSFM_HTTP_WORKER_SLOT="$reports/fixtures-$mode/$worker.json" BSFM_HTTP_STOP="$stop" \
            BSFM_HTTP_COVERAGE="$reports/http-$mode" PATH="$reports/bin:$PATH" \
            TMPDIR="$reports/tmp-$mode" tests/Http/bin/run-installed.sh "$mode" \
            >"$log" 2>&1 &
        workers+=("$!")
        worker_logs+=("$log")
    done
done

for mode in 0 1; do
    for ((worker = 1; worker <= processes; worker++)); do
        pid=${workers[mode * processes + worker - 1]}
        while [[ ! -L "$reports/fixtures-$mode/$worker.json" ]]; do
            if ! kill -0 "$pid" 2>/dev/null; then
                exit 1
            fi
            sleep .1
        done
    done
done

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
