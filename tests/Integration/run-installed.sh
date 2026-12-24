#!/usr/bin/env bash
# Checks that tests/Http/bin/run-installed.sh gives the failure of the
# installed path to its caller, and that on exit it stops only the processes
# of its run and removes only its own work folder.
#
# It needs the environment of tests/Http/bin/setup.sh: HTTP_TEST_BOOKSTACK,
# DB_DATABASE, DB_USERNAME, DB_PASSWORD and, if necessary, DB_HOST and DB_PORT.
# HTTP_TEST_WORK is the parent of the disposable folders (default TMPDIR, else /tmp).
#
# Each scenario runs, also after a failure of an earlier one. The exit code is
# 1 if a scenario fails.
#
# Usage: bash tests/Integration/run-installed.sh
set -euo pipefail

runner=tests/Http/bin/run-installed.sh
[ -x "$runner" ] || { echo "Missing executable $runner." >&2; exit 1; }

parent=$(mktemp -d "${HTTP_TEST_WORK:-${TMPDIR:-/tmp}}/run-installed-test.XXXXXX")
parent=$(cd "$parent" && pwd -P)
decoy_folder="$parent/bsfm-http.decoy"
mkdir "$decoy_folder"
echo decoy > "$decoy_folder/file"
# A process of another run. Its command line names its own folder.
php -r 'sleep(600);' -- "$decoy_folder/" &
decoy_pid=$!
# The processes that a failed scenario can leave: one "PID start-time" per line.
leftovers="$parent/leftovers"
: > "$leftovers"

# The start time of a process that is not a zombie, empty if it is gone.
start_time() {
    local stat
    stat=$(cat "/proc/$1/stat" 2>/dev/null) || return 0
    stat=${stat##*) }
    read -r -a fields <<< "$stat"
    [ "${fields[0]}" = Z ] || echo "${fields[19]}"
}

# True while the process with this PID and this start time runs.
is_running() {
    [ -n "$2" ] && [ "$(start_time "$1")" = "$2" ]
}

finish() {
    local pid start
    while read -r pid start; do
        if is_running "$pid" "$start"; then
            kill -KILL "$pid" 2>/dev/null || true
        fi
    done < "$leftovers"
    kill "$decoy_pid" 2>/dev/null || true
    wait "$decoy_pid" 2>/dev/null || true
    rm -rf -- "$parent"
}
trap finish EXIT

# The PIDs of the processes whose command line names the folder.
pids_of() {
    local proc cmdline
    for proc in /proc/[0-9]*; do
        cmdline=$(tr '\0' ' ' 2>/dev/null < "$proc/cmdline") || continue
        if [[ "$cmdline" == *"$1/"* ]]; then
            echo "${proc#/proc/}"
        fi
    done
}

work_folder() {
    sed -n 's/^Work folder: //p' "$1"
}

check_folder() {
    [[ "$1" == "$parent"/bsfm-http.* ]] || { echo "Unexpected work folder: $1" >&2; exit 1; }
}

check_cleanup() {
    local folder=$1
    check_folder "$folder"
    [ ! -e "$folder" ] || { echo "The work folder is still there: $folder" >&2; exit 1; }
    [ -z "$(pids_of "$folder")" ] || { echo "Processes of $folder are still running." >&2; exit 1; }
    kill -0 "$decoy_pid" || { echo "The process of another run was stopped." >&2; exit 1; }
    [ "$(cat "$decoy_folder/file")" = decoy ] || { echo "The folder of another run was changed." >&2; exit 1; }
}

export HTTP_TEST_WORK=$parent

# A php command for setup.sh. "php artisan migrate" becomes a long process
# that works in the instance, but does not name the work folder in its command
# line. The tables of the schema stay as they are. Other commands go to php.
fake_bin="$parent/fake-bin"
mkdir "$fake_bin"
cat > "$fake_bin/php" <<EOF
#!/usr/bin/env bash
case "\$*" in
    'artisan migrate --force')
        echo "\$\$ \$PWD" > "$parent/migration.tmp"
        mv "$parent/migration.tmp" "$parent/migration"
        exec sleep 600 ;;
    *drop-tables.php*) exit 0 ;;
esac
exec "$(command -v php)" "\$@"
EOF
chmod 755 "$fake_bin/php"

# Starts a run that stops in the migration of setup.sh. Sets runner_pid,
# folder, migration_pid and migration_start.
start_run_in_migration() {
    rm -f "$parent/migration"
    PATH="$fake_bin:$PATH" "$runner" 0 > "$1" 2>&1 &
    runner_pid=$!
    for _ in $(seq 1 600); do
        [ ! -f "$parent/migration" ] || break
        kill -0 "$runner_pid" 2>/dev/null || break
        sleep 0.2
    done
    [ -f "$parent/migration" ] || { cat "$1" >&2; echo 'The run did not reach the migration.' >&2; exit 1; }
    folder=$(work_folder "$1")
    check_folder "$folder"
    local cwd
    read -r migration_pid cwd < "$parent/migration"
    migration_start=$(start_time "$migration_pid")
    echo "$migration_pid $migration_start" >> "$leftovers"
    [ "$cwd" = "$folder/instance" ] || { echo "Unexpected folder of the migration: $cwd" >&2; exit 1; }
    is_running "$migration_pid" "$migration_start" || { echo 'The migration is not running.' >&2; exit 1; }
    [[ "$(tr '\0' ' ' < "/proc/$migration_pid/cmdline")" != *"$folder"* ]] \
        || { echo 'The command line of the migration names the work folder.' >&2; exit 1; }
}

stop_run() {
    kill -TERM "$runner_pid"
    status=0
    wait "$runner_pid" || status=$?
    tail -n 3 "$1"
    [ "$status" = 143 ] || { echo "Expected exit code 143 after SIGTERM, got $status." >&2; exit 1; }
}

unknown_mode() {
    local status=0
    "$runner" 2 > "$parent/usage.log" 2>&1 || status=$?
    [ "$status" = 2 ] || { echo "Expected exit code 2 for an unknown route cache mode, got $status." >&2; exit 1; }
    echo 'Unknown route cache mode refused.'
}

# Without the module, every HTTP check of the installed path fails.
failure_without_module() {
    local status=0
    "$runner" 0 --without-module > "$parent/failed.log" 2>&1 || status=$?
    tail -n 5 "$parent/failed.log"
    [ "$status" != 0 ] || { echo 'The run passed without the module.' >&2; exit 1; }
    grep -Fx 'Route cache mode: 0' "$parent/failed.log"
    grep -F 'module=0 route_cache=0' "$parent/failed.log"
    check_cleanup "$(work_folder "$parent/failed.log")"
    echo "Failure of the installed path propagated: exit code $status."
}

# A command after "--" runs instead of Pest, on the ready instance, with the
# fixtures of the run. Its exit code goes to the caller, and its processes stop.
custom_command() {
    local log="$parent/command.log" status=0
    # shellcheck disable=SC2016 # The command expands the variables itself.
    "$runner" 0 -- bash -c 'php -r "sleep(600);" & echo "Command child: $!"; test -s "$HTTP_TEST_FIXTURES" && echo "Command fixtures: ok"; exit 7' \
        > "$log" 2>&1 || status=$?
    tail -n 4 "$log"
    [ "$status" = 7 ] || { echo "Expected exit code 7 of the command, got $status." >&2; exit 1; }
    grep -F 'module=1 route_cache=0' "$log"
    grep -Fx 'Command fixtures: ok' "$log"
    ! grep -F 'Pest PHP:' "$log" || { echo 'Pest ran instead of the command.' >&2; exit 1; }
    local child
    child=$(sed -n 's/^Command child: //p' "$log")
    [ -n "$child" ] && [ ! -d "/proc/$child" ] || { echo "The child $child of the command still runs." >&2; exit 1; }
    check_cleanup "$(work_folder "$log")"
    echo "Command ran instead of Pest: exit code $status, child $child stopped."
}

# A process of the run that does not name the work folder stops before the
# runner removes the folder.
stop_in_setup() {
    local log="$parent/setup-stopped.log"
    start_run_in_migration "$log"
    stop_run "$log"
    ! is_running "$migration_pid" "$migration_start" \
        || { echo "The migration process $migration_pid still runs after the run stopped." >&2; exit 1; }
    check_cleanup "$folder"
    echo "Run stopped in the setup: migration process $migration_pid stopped, exit code $status."
}

# A process outside the run that names the work folder stays.
observer_stays() {
    local log="$parent/observed.log" observer_pid observer_start
    start_run_in_migration "$log"
    tail -f -- "$folder/instance/.env" > /dev/null &
    observer_pid=$!
    observer_start=$(start_time "$observer_pid")
    echo "$observer_pid $observer_start" >> "$leftovers"
    stop_run "$log"
    is_running "$observer_pid" "$observer_start" \
        || { echo "The observer $observer_pid outside the run was stopped." >&2; exit 1; }
    kill "$observer_pid"
    wait "$observer_pid" 2>/dev/null || true
    check_cleanup "$folder"
    echo "Observer $observer_pid outside the run stayed, exit code $status."
}

# Stop a run while its services answer.
stop_in_checks() {
    local log="$parent/stopped.log" running
    "$runner" 1 > "$log" 2>&1 &
    runner_pid=$!
    for _ in $(seq 1 600); do
        if grep -qF 'Instance ready: module=1 route_cache=1' "$log"; then
            break
        fi
        kill -0 "$runner_pid" 2>/dev/null || break
        sleep 0.5
    done
    folder=$(work_folder "$log")
    check_folder "$folder"
    running=$(pids_of "$folder" | wc -l)
    [ "$running" -ge 3 ] || { cat "$log" >&2; echo "Expected the services of the run, found $running processes." >&2; exit 1; }
    stop_run "$log"
    check_cleanup "$folder"
    echo "Stopped run cleaned up: $running processes stopped, exit code $status."
}

# A module ZIP that does not have the expected SHA-256 is not installed.
wrong_module_zip() {
    local log="$parent/wrong-zip.log" status=0
    echo 'Not the release ZIP.' > "$parent/module.zip"
    HTTP_TEST_MODULE_ZIP="$parent/module.zip" HTTP_TEST_MODULE_ZIP_SHA256=$(printf '0%.0s' $(seq 1 64)) \
        "$runner" 0 -- true > "$log" 2>&1 || status=$?
    tail -n 3 "$log"
    [ "$status" != 0 ] || { echo 'The run used a module ZIP with another SHA-256.' >&2; exit 1; }
    grep -F 'does not have the expected SHA-256' "$log"
    ! grep -F 'successfully installed' "$log" || { echo 'The run installed the module ZIP.' >&2; exit 1; }
    check_cleanup "$(work_folder "$log")"
    echo "Module ZIP with another SHA-256 refused: exit code $status."
}

failed=0
for scenario in unknown_mode failure_without_module custom_command wrong_module_zip stop_in_setup observer_stays stop_in_checks; do
    echo "== $scenario"
    # A subshell in the background keeps "set -e" for the scenario.
    ( "$scenario" ) &
    if wait $!; then
        echo "PASS $scenario"
    else
        echo "FAIL $scenario"
        failed=1
    fi
done

[ "$failed" = 0 ] || { echo 'Installed run checks failed.' >&2; exit 1; }
echo 'Installed run checks passed.'
