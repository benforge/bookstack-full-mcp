#!/usr/bin/env bash
# Runs the HTTP checks against the installed module in one route cache mode.
#
# 1. Makes a private work folder (mode 0700) for this run only.
# 2. Builds the instance in this folder with setup.sh, then runs the HTTP suite,
#    or the command after "--" instead.
# 3. On exit, also after a failure or a signal, stops the processes of the
#    run and waits until they are gone, then removes the folder. Other
#    processes and folders stay as they are, also if they name the folder.
#
# Each step starts with BSFM_HTTP_RUN=<work folder> in its environment. Its
# child processes get it too. The processes of the run are the processes that
# have this variable, whatever their command line and working folder.
#
# The exit code is the exit code of the step that failed, 128 + the signal
# number after a signal, or 1 if the cleanup failed.
#
# Usage: tests/Http/bin/run-installed.sh <0|1> [--without-module] [-- <command>...]
#   0 runs without the route cache, 1 with it. --without-module goes to setup.sh.
#   The command runs from the repository on the ready instance, with the
#   variables below. Its processes are processes of the run.
#
# Environment:
#   HTTP_TEST_WORK      Parent folder of the work folder (default TMPDIR, else /tmp).
#   HTTP_TEST_PEST_PHP  PHP binary that runs Pest (default php).
#   The other variables of setup.sh. This script sets HTTP_TEST_ROOT,
#   HTTP_TEST_ROUTE_CACHE and HTTP_TEST_FIXTURES.
set -euo pipefail

case "${1:-}" in
    0 | 1) mode=$1 ;;
    *) echo "Usage: run-installed.sh <0|1> [--without-module] [-- <command>...]" >&2; exit 2 ;;
esac
shift
setup_args=()
while [ $# -gt 0 ] && [ "$1" != -- ]; do
    setup_args+=("$1")
    shift
done
[ $# -eq 0 ] || shift

repo=$(cd "$(dirname "$0")/../../.." && pwd)
pest_php=${HTTP_TEST_PEST_PHP:-php}
root=$(mktemp -d "${HTTP_TEST_WORK:-${TMPDIR:-/tmp}}/bsfm-http.XXXXXX")
root=$(cd "$root" && pwd -P)
chmod 700 "$root"
step_pid=
worker_schema=
worker_slot=${BSFM_HTTP_WORKER_SLOT:-}

run_tag="BSFM_HTTP_RUN=$root"

# The PIDs of the processes of the run. This shell and its helpers do not have
# the variable, because only the steps get it.
own_pids() {
    grep -lzxF -- "$run_tag" /proc/[0-9]*/environ 2>/dev/null | cut -d / -f 3 || true
}

stop_own_processes() {
    local -a pids
    mapfile -t pids < <(own_pids)
    [ "${#pids[@]}" -ne 0 ] || return 0
    echo "Stopping ${#pids[@]} processes of the run."
    kill -TERM -- "${pids[@]}" 2>/dev/null || true
    for _ in $(seq 1 50); do
        [ -n "$(own_pids)" ] || return 0
        sleep 0.2
    done
    mapfile -t pids < <(own_pids)
    [ "${#pids[@]}" -eq 0 ] || kill -KILL -- "${pids[@]}" 2>/dev/null || true
    sleep 0.5
    [ -z "$(own_pids)" ]
}

cleanup() {
    local status=$?
    trap - EXIT INT TERM HUP
    set +e
    if ! stop_own_processes; then
        echo "Some processes of the run did not stop: $(own_pids | tr '\n' ' ')" >&2
        echo "The work folder $root stays for inspection." >&2
        exit 1
    fi
    [ -z "$step_pid" ] || wait "$step_pid" 2>/dev/null
    if [[ -n "$worker_schema" ]]; then
        if ! "${BSFM_COVERAGE_PHP:-php}" "$repo/tests/Http/bin/worker-schema.php" drop "$worker_schema"; then
            echo "Cannot remove worker database $worker_schema." >&2
            exit 1
        fi
    fi
    rm -rf -- "$root"
    if [ -e "$root" ]; then
        echo "Cannot remove the work folder $root." >&2
        exit 1
    fi
    echo "Removed the work folder. Exit code: $status."
    exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# Runs one step in the background, so that a signal stops the wait at once.
run_step() {
    BSFM_HTTP_RUN=$root "$@" &
    step_pid=$!
    local status=0
    wait "$step_pid" || status=$?
    step_pid=
    return "$status"
}

if [[ -n "$worker_slot" ]]; then
    # Defer the exit trap until the schema is recorded for cleanup.
    signal=0
    trap 'signal=129' HUP
    trap 'signal=130' INT
    trap 'signal=143' TERM
    schema=bsfm_$("${BSFM_COVERAGE_PHP:-php}" -r 'echo bin2hex(random_bytes(12));')
    (
        trap '' HUP INT TERM
        exec "${BSFM_COVERAGE_PHP:-php}" "$repo/tests/Http/bin/worker-schema.php" create "$schema"
    )
    worker_schema=$schema
    trap 'exit 129' HUP
    trap 'exit 130' INT
    trap 'exit 143' TERM
    if (( signal != 0 )); then
        exit "$signal"
    fi
    export DB_DATABASE=$schema HTTP_TEST_PORT=0 HTTP_TEST_CIMD_PORT=0 HTTP_TEST_CIMD_UNTRUSTED_PORT=0 HTTP_TEST_CIMD_SLOW_PORT=0
fi

echo "Work folder: $root"
echo "Route cache mode: $mode"
export HTTP_TEST_ROOT=$root HTTP_TEST_ROUTE_CACHE=$mode HTTP_TEST_FIXTURES=$root/run/fixtures.json
run_step "$repo/tests/Http/bin/setup.sh" "${setup_args[@]}"
cd "$repo"
if [[ -n "$worker_slot" ]]; then
    ln -s "$HTTP_TEST_FIXTURES" "$worker_slot"
    while [[ ! -e "${BSFM_HTTP_STOP:?}" ]]; do
        sleep .1
    done
elif [ $# -gt 0 ]; then
    run_step "$@"
else
    echo "Pest PHP: $("$pest_php" -r 'echo PHP_VERSION;')"
    run_step "$pest_php" vendor/bin/pest -c phpunit.http.xml --colors=never
fi
