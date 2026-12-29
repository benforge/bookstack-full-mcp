#!/usr/bin/env bash
# Run the mutation batches of tests/Mutation/batches.json on disposable BookStack hosts.
#
# Usage: scripts/check-mutation.sh [batch name...]
# Without a name, run all the batches. First refuse an invalid manifest or test
# suite, as scripts/mutation-batches.php does. The batches of route cache modes
# 0 and 1 run at the same time. HTTP_TEST_PROCESSES gives the number of CPUs for
# each mode, for example 4 for one batch on a CI runner with 4 CPUs:
# pest-plugin-mutate 5.0.2 counts the CPUs that taskset allows, because it does
# not accept --processes for a mutant.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/harness-lock.sh" "$@"

export BSFM_COVERAGE_PHP
BSFM_COVERAGE_PHP=$(command -v php)
pest_php=${HTTP_TEST_PEST_PHP:-$BSFM_COVERAGE_PHP}
plan=$("$pest_php" scripts/mutation-batches.php "$@")
scripts/check-http.sh

for binary in "$BSFM_COVERAGE_PHP" "$pest_php"; do
    if ! "$binary" -r 'exit(extension_loaded("pcov") ? 0 : 1);'; then
        echo 'Enable PCOV on the PHP executables that run Pest and BookStack.' >&2
        exit 2
    fi
done

processes=${HTTP_TEST_PROCESSES:-1}
if [[ ! $processes =~ ^[1-9][0-9]*$ ]]; then
    echo 'Set HTTP_TEST_PROCESSES to a positive number of CPUs for each route cache mode.' >&2
    exit 2
fi
# Allow 1.5 times the longest batch, rounded up to whole minutes.
# With 1 CPU per mode, oauth-authorize took 1067 s (limit 27 minutes).
# https://github.com/benforge/bookstack-full-mcp/actions/runs/52093105817
# With 4 CPUs per mode, oauth-grant-store took 431 s in the latest resolution.
# https://github.com/benforge/bookstack-full-mcp/actions/runs/52245404407
# With 2 or more CPUs per mode, rights-module and rights-routing need longer limits.
limit=$((processes == 1 ? 1620 : 660))

modes=$(cut -f2 <<<"$plan" | sort -u)

# Give each mode its own CPUs from the CPUs that this process can use.
declare -a cpus=()
for range in $(taskset -pc $$ | sed 's/.*: //; s/,/ /g'); do
    if [[ $range == *-* ]]; then
        cpus+=($(seq "${range%-*}" "${range#*-}"))
    else
        cpus+=("$range")
    fi
done
if (( ${#cpus[@]} < processes * $(wc -w <<<"$modes") )); then
    echo "The mutation batches need $processes CPUs for each route cache mode." >&2
    exit 2
fi

umask 077
reports=$(mktemp -d "$HTTP_TEST_WORK/bsfm-mutation.XXXXXX")
reports=$(cd "$reports" && pwd -P)
source "$(dirname "${BASH_SOURCE[0]}")/bench-workers.sh"

cleanup() {
    local status=$?
    trap - EXIT INT TERM HUP
    bench_stop || status=1
    find "$reports" -depth -delete
    exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

mkdir "$reports/bin"
ln -s "$PWD/scripts/coverage-php.sh" "$reports/bin/php"
export BSFM_COVERAGE_COLLECTOR="$PWD/scripts/collect-http-coverage.php" BSFM_MUTATION_REPORTS="$reports"
"$BSFM_COVERAGE_PHP" scripts/build-module.php "$HTTP_TEST_BOOKSTACK" "$reports/build/bookstack-full-mcp"
export HTTP_TEST_MODULE_ZIP="$reports/bookstack-full-mcp.zip"
"$BSFM_COVERAGE_PHP" scripts/zip-folder.php "$reports/build/bookstack-full-mcp" "$HTTP_TEST_MODULE_ZIP"

# One BookStack instance for each mutant process. tests/Pest.php installs the
# mutant in it and adds the host coverage to the coverage of the test.
bench_start_workers "$modes" "$reports/coverage-@MODE@-@WORKER@"
bench_wait_workers "$modes"

# Run again on the original code, each in its own slot, the tests that killed
# the mutants of a batch. A test can fail on a mutant for a reason of its slot:
# a slot that is badly installed, an order dependence in the filtered tests, or
# a state that an earlier mutant left. The slots run at the same time, as the
# mutant processes did. Each slot runs one Pest process on its own CPU of the
# mode. The control must end in the time that the batch limit leaves.
# scripts/check-mutation-report.php saves the plan when it accepts the report.
# This script keeps the digest of the plan as a witness. scripts/check-mutation-control.php
# prints the plan, then reads the logs and the exit codes that the runs leave in
# the folder of the records, and refuses what is missing or differs from the plan.
# Usage: run_control <batch> <records> <CPU list> <batch limit in seconds>
# SECONDS counts from the start of the batch.
run_control() {
    local name=$1 records=$2 cpu_list=$3 left slot filter plan pid log digest failed=0
    local -a cpus pids=() logs=()
    IFS=, read -ra cpus <<<"$cpu_list"
    digest=$(sha256sum "$records/control-plan.json") || return 1
    digest=${digest%% *}
    plan=$("$pest_php" scripts/check-mutation-control.php plan "$records") || return 1
    left=$(($4 > SECONDS ? $4 - SECONDS : 1))
    while IFS=$'\t' read -r slot filter; do
        [[ -n $slot ]] || continue
        logs+=("$records/control-$slot.log")
        (
            status=0
            # Give the pattern as its own argument. With --filter=<pattern>, the
            # parser of PHPUnit cuts the pattern at the first equal sign, and the
            # pattern of a test name with "=" is no longer valid.
            TEST_TOKEN=$slot timeout --kill-after=20s "$left" taskset --cpu-list "${cpus[slot - 1]:-$cpu_list}" "$pest_php" vendor/bin/pest \
                -c phpunit.mutation.xml --colors=never --do-not-record-test-run-history \
                "--testsuite=$name" --filter "$filter" --log-junit "$records/control-$slot.xml" >"$records/control-$slot.log" 2>&1 || status=$?
            echo "$status" >"$records/control-$slot.status"
            exit "$status"
        ) &
        pids+=("$!")
    done <<<"$plan"
    for pid in "${pids[@]}"; do
        wait "$pid" || failed=1
    done
    for log in "${logs[@]}"; do
        cat "$log"
    done
    "$pest_php" scripts/check-mutation-control.php verify "$name" "$records" "$digest" || failed=1
    return "$failed"
}

# Run one batch and check its report. The plugin gives the exit code of the
# minimum score. scripts/check-mutation-report.php finds the other problems.
run_batch() {
    local name=$1 min=$2 paths=$3 cpu_list=$4 log="$reports/batch-$1.log" status=0 control=0 control_start
    # The php of each mutant process records how the process ended here.
    local records="$reports/records/$1"
    local batch_processes=$processes batch_limit=$limit
    # Bootstrap runs on every request. Concurrent mutants repeat nearly the
    # whole HTTP suite and exceed the timeout based on one serial run.
    if [[ $name == rights-module ]]; then
        cpu_list=${cpu_list%%,*}
        batch_processes=1
        # With 4 CPUs per mode, this batch took 614 s in the locked resolution.
        # https://github.com/benforge/bookstack-full-mcp/actions/runs/52266775384
        # For 2 or more CPUs per mode, allow 16 minutes (960 s).
        batch_limit=$((processes == 1 ? limit : 960))
    elif [[ $name == rights-routing ]]; then
        # With 4 CPUs per mode, this batch took 527 s in the locked resolution.
        # https://github.com/benforge/bookstack-full-mcp/actions/runs/52558193494
        # For 2 or more CPUs per mode, allow 14 minutes (840 s).
        batch_limit=$((processes == 1 ? limit : 840))
    fi
    printf '\nMutation batch %s, route cache mode %s, CPUs %s\n' "$name" "$HTTP_TEST_ROUTE_CACHE" "$cpu_list"
    mkdir -p "$records"
    SECONDS=0
    BSFM_MUTATION_RECORDS="$records" timeout --kill-after=20s "$batch_limit" taskset --cpu-list "$cpu_list" "$pest_php" -d pcov.enabled=1 vendor/bin/pest \
        -c phpunit.mutation.xml --colors=never --do-not-record-test-run-history --mutate --parallel --no-cache \
        "--testsuite=$name" "--path=$paths" "--min=$min" >"$log" 2>&1 || status=$?
    cat "$log"
    "$pest_php" scripts/check-mutation-report.php "$name" "$batch_processes" "$log" "$min" "$records" || status=1
    if (( status == 0 )); then
        printf '\nControl of batch %s, on the original code\n' "$name"
        control_start=$SECONDS
        run_control "$name" "$records" "$cpu_list" "$batch_limit" || control=1
        printf 'Control of batch %s: exit %d, %d s\n' "$name" "$control" "$((SECONDS - control_start))"
        status=$((status | control))
    fi
    # The limit covers all the phases of the batch, not only Pest.
    if (( SECONDS > batch_limit )); then
        printf 'Batch %s: took %d s, over its limit of %d s.\n' "$name" "$SECONDS" "$batch_limit"
        status=1
    fi
    printf 'Batch %s: %s, minimum %s %%, exit %d, %d s\n' "$name" \
        "$(grep -m1 '^  Score: ' "$log" | tr -s ' ' | sed 's/^ //')" "$min" "$status" "$SECONDS"
    return "$status"
}

position=0
for mode in $modes; do
    cpu_list=$(IFS=,; echo "${cpus[*]:position * processes:processes}")
    position=$((position + 1))
    (
        export HTTP_TEST_ROUTE_CACHE=$mode HTTP_TEST_FIXTURES_DIR="$reports/fixtures-$mode" TEST_TOKEN=1
        export TMPDIR="$reports/tmp-$mode" BSFM_HTTP_COVERAGE="$reports/coverage-$mode-1"
        export PATH="$reports/bin:$PATH"
        # BookStack CLI calls must use the database in the worker's .env.
        unset DB_DATABASE
        status=0
        while IFS=$'\t' read -r name batch_mode min paths; do
            if [[ $batch_mode == "$mode" ]]; then
                run_batch "$name" "$min" "$paths" "$cpu_list" || status=1
            fi
        done <<<"$plan"
        exit "$status"
    ) >"$reports/mode-$mode.log" 2>&1 &
    suites+=("$!")
done

status=0
position=0
for mode in $modes; do
    wait "${suites[position]}" || status=1
    cat "$reports/mode-$mode.log"
    position=$((position + 1))
done
suites=()
printf '\nMutation batches:\n'
grep -h '^Batch ' "$reports"/mode-*.log
exit "$status"
