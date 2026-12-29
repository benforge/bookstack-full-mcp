#!/usr/bin/env bash
# Start and stop the BookStack worker instances of the HTTP checks.
#
# Source this file from scripts/run-parallel.sh and scripts/check-mutation.sh.
# The sourcing script sets "reports" (the private folder of the run) and
# "processes" (the workers of each route cache mode) first. It adds the PID of
# each suite that it starts to the "suites" array. Call "bench_stop" in the exit
# trap: it creates the stop file that ends the workers.

declare -a workers=() worker_logs=() suites=()

# Start one worker instance for each worker of each route cache mode.
# Usage: bench_start_workers "<modes>" "<coverage folder, with @MODE@ and @WORKER@>"
# Each worker links its fixture file in fixtures-<mode>/<worker>.json, then waits
# for the stop file. The log of a worker is bench-<mode>-<worker>.log.
bench_start_workers() {
    local mode worker coverage log
    for mode in $1; do
        mkdir -p "$reports/fixtures-$mode" "$reports/tmp-$mode"
        for ((worker = 1; worker <= processes; worker++)); do
            coverage=${2//@MODE@/$mode}
            coverage=${coverage//@WORKER@/$worker}
            mkdir -p "$coverage"
            log="$reports/bench-$mode-$worker.log"
            BSFM_HTTP_WORKER_SLOT="$reports/fixtures-$mode/$worker.json" BSFM_HTTP_STOP="$reports/stop" \
                BSFM_HTTP_COVERAGE="$coverage" PATH="$reports/bin:$PATH" \
                TMPDIR="$reports/tmp-$mode" tests/Http/bin/run-installed.sh "$mode" \
                >"$log" 2>&1 &
            workers+=("$!")
            worker_logs+=("$log")
        done
    done
}

# Wait until each worker has linked its fixture file. Fail when a worker exits first.
# Usage: bench_wait_workers "<modes>", with the modes of bench_start_workers.
bench_wait_workers() {
    local mode worker pid index=0
    for mode in $1; do
        for ((worker = 1; worker <= processes; worker++)); do
            pid=${workers[index]}
            index=$((index + 1))
            while [[ ! -L "$reports/fixtures-$mode/$worker.json" ]]; do
                if ! kill -0 "$pid" 2>/dev/null; then
                    return 1
                fi
                sleep .1
            done
        done
    done
}

# Stop the suites and the workers. Print the log of each worker that failed.
# Fail when a worker failed. Call it once, in the exit trap.
bench_stop() {
    local failed=0 pid worker
    touch "$reports/stop"
    if (( ${#suites[@]} != 0 )); then
        for pid in $(jobs -pr); do
            if [[ " ${suites[*]} " == *" $pid "* ]]; then
                kill -TERM "$pid" 2>/dev/null || true
            fi
        done
        wait "${suites[@]}" || true
    fi
    for worker in "${!workers[@]}"; do
        if ! wait "${workers[worker]}"; then
            cat "${worker_logs[worker]}" >&2
            failed=1
        fi
    done
    return "$failed"
}
