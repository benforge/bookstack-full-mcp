#!/usr/bin/env bash
# Starts or stops the BookStack instance of the demonstration films.
#
# Usage:
#   scripts/demo/bench.sh up <work-folder>     builds the instance when it is missing,
#                                              recreates the demonstration data, and
#                                              starts BookStack on 127.0.0.1
#   scripts/demo/bench.sh down <work-folder>   stops BookStack
#   scripts/demo/bench.sh run <work-folder> <command> [<argument>...]
#                                              runs "up", then the command with
#                                              DEMO_URL and DEMO_ACCOUNTS set, then
#                                              "down", also when the command fails.
#                                              It exits with the exit code of the
#                                              command.
#
# "down" stops only the BookStack server of the work folder: the PHP server of
# the instance, with the PID of bookstack.pid. When the PID file names another
# process, "down" sends no signal and removes the file. When the server does
# not stop in time, "down" keeps the file and exits with 1. When BookStack does
# not answer after "up" starts it, "up" stops it and exits with 1.
#
# "up" keeps an instance that exists: the module keeps its key and its OAuth
# connections, and scripts/demo/seed.php recreates the data. To build a new
# instance, for example for a new module version, run "down" and remove
# <work-folder>/instance first.
#
# The work folder gets the instance, the account passwords (accounts.json,
# mode 0600), the server log and its PID file. Keep it outside the repository.
#
# Environment:
#   DEMO_BOOKSTACK      BookStack v26.12.1 with its production dependencies. Required.
#   DEMO_PORT           HTTP port of BookStack (default 8080).
#   DEMO_MODULE_ZIP     Module ZIP to install, for example a release ZIP. By default,
#                       the script builds the module from this checkout.
#   DEMO_TABLE_PREFIX   Table prefix of the instance (default bsfm_demo_).
#   DB_HOST, DB_PORT    MySQL server (default 127.0.0.1 and 3306).
#   DB_DATABASE, DB_USERNAME, DB_PASSWORD
#                       Schema of the instance and its account. Required. The
#                       password is read from the environment only.
#   DEMO_START_TIMEOUT  Whole seconds for BookStack to answer GET /status (default 20).
#                       Each request of the check ends when this time ends.
#   DEMO_STOP_TIMEOUT   Whole seconds for BookStack to stop (default 5).
set -euo pipefail

usage() {
    echo "Usage: bench.sh <up|down> <work-folder>, or bench.sh run <work-folder> <command> [<argument>...]" >&2
    exit 2
}
case "${1:-}" in
    up | down) action=$1; [ "$#" -eq 2 ] || usage ;;
    run) action=$1; [ "$#" -ge 3 ] || usage ;;
    *) usage ;;
esac
[ -n "${2:-}" ] || usage
mkdir -p -m 700 "$2"
work=$(cd "$2" && pwd -P)
shift 2
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
instance=$work/instance
pid_file=$work/bookstack.pid
router=$instance/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
start_timeout=${DEMO_START_TIMEOUT:-20}
stop_timeout=${DEMO_STOP_TIMEOUT:-5}
for timeout in "$start_timeout" "$stop_timeout"; do
    [[ $timeout =~ ^[1-9][0-9]{0,5}$ ]] || { echo "DEMO_START_TIMEOUT and DEMO_STOP_TIMEOUT are whole seconds." >&2; exit 2; }
done

# True when the process is the BookStack server of this work folder:
# php -S 127.0.0.1:<port> <router of this instance>.
is_bench_server() {
    local arguments=()
    [[ $1 =~ ^[0-9]+$ ]] && [ -r "/proc/$1/cmdline" ] || return 1
    mapfile -d '' arguments < "/proc/$1/cmdline" || return 1
    [ "${#arguments[@]}" -eq 4 ] && [ "${arguments[1]}" = -S ] && [[ ${arguments[2]} == 127.0.0.1:* ]] \
        && [ "${arguments[3]}" = "$router" ]
}

# True when one of the processes runs. A zombie has ended.
any_running() {
    local pid state
    for pid in "$@"; do
        state=$(ps -o stat= -p "$pid" 2> /dev/null) && [[ $state != Z* ]] && return 0
    done
    return 1
}

stop_server() {
    if [ ! -f "$pid_file" ]; then
        echo "BookStack is not running."
        return 0
    fi
    local pid workers
    pid=$(cat "$pid_file")
    if ! is_bench_server "$pid"; then
        echo "The PID in $pid_file is not the BookStack server of $work: no signal sent, PID file removed."
        rm -f "$pid_file"
        return 0
    fi
    # The workers of PHP_CLI_SERVER_WORKERS stop with the server.
    mapfile -t workers < <(pgrep -P "$pid" || true)
    kill -TERM "$pid"
    for _ in $(seq 1 $((stop_timeout * 10))); do
        if ! any_running "$pid" "${workers[@]}"; then
            rm -f "$pid_file"
            echo "BookStack stopped."
            return 0
        fi
        sleep 0.1
    done
    echo "BookStack (PID $pid) did not stop in $stop_timeout s: $pid_file is kept." >&2
    return 1
}

if [ "$action" = down ]; then
    stop_server
    exit
fi

for variable in DEMO_BOOKSTACK DB_DATABASE DB_USERNAME DB_PASSWORD; do
    [ -n "${!variable:-}" ] || { echo "$variable is not set." >&2; exit 2; }
done
[ -f "$DEMO_BOOKSTACK/vendor/autoload.php" ] || { echo "Install BookStack v26.12.1 in $DEMO_BOOKSTACK first." >&2; exit 2; }
port=${DEMO_PORT:-8080}
prefix=${DEMO_TABLE_PREFIX:-bsfm_demo_}
export DB_HOST=${DB_HOST:-127.0.0.1} DB_PORT=${DB_PORT:-3306} DB_TABLE_PREFIX=$prefix

build_instance() {
    cp -a "$DEMO_BOOKSTACK" "$instance"
    rm -rf "$instance/.git"
    cat > "$instance/.env" <<EOF
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));')
APP_URL=http://127.0.0.1:$port
APP_THEME=bsfm-demo
DB_HOST=$DB_HOST
DB_PORT=$DB_PORT
DB_DATABASE=$DB_DATABASE
DB_USERNAME=$DB_USERNAME
DB_TABLE_PREFIX=$prefix
MAIL_DRIVER=log
CACHE_DRIVER=file
SESSION_DRIVER=file
DISABLE_EXTERNAL_SERVICES=true
RECYCLE_BIN_LIFETIME=30
EOF
    mkdir -p "$instance/themes/bsfm-demo"
    printf '<?php\n' > "$instance/themes/bsfm-demo/functions.php"
    php "$repo/tests/Http/bin/drop-tables.php" "$prefix"
    (cd "$instance" && php artisan migrate --force)

    local zip_file=${DEMO_MODULE_ZIP:-}
    if [ -z "$zip_file" ]; then
        rm -rf "$work/build"
        php "$repo/scripts/build-module.php" "$instance" "$work/build/bookstack-full-mcp"
        zip_file=$work/bookstack-full-mcp.zip
        rm -f "$zip_file"
        php "$repo/scripts/zip-folder.php" "$work/build/bookstack-full-mcp" "$zip_file"
    fi
    echo "Module ZIP: $(basename "$zip_file"), SHA-256 $(sha256sum "$zip_file" | cut -d' ' -f1)"
    (cd "$instance" && printf 'yes\n' | php artisan bookstack:install-module "$zip_file")
    (cd "$instance" && php artisan bookstack-full-mcp:install)
    # Claude Code and Codex CLI, as docs/guide/install.md allows them.
    cat > "$instance/storage/bookstack-full-mcp/settings.json" <<'EOF'
{
    "client_metadata_origins": ["https://claude.ai", "https://chatgpt.com"],
    "native_client_ids": [
        "https://claude.ai/oauth/claude-code-client-metadata",
        "https://chatgpt.com/oauth/codex/client.json"
    ]
}
EOF
}

# The time in milliseconds.
milliseconds() {
    echo $(($(date +%s%N) / 1000000))
}

# Starts BookStack and waits until the server of the instance answers. Each
# request ends when the start timeout ends: a server that accepts the
# connection but does not answer cannot keep the bench. When it does not answer
# in time, stops it.
start_server() {
    (cd "$instance/public" && PHP_CLI_SERVER_WORKERS=4 exec nohup php -S "127.0.0.1:$port" "$router" \
        > "$work/bookstack.log" 2>&1) &
    local pid=$! now deadline left
    echo "$pid" > "$pid_file"
    deadline=$(($(milliseconds) + start_timeout * 1000))
    while now=$(milliseconds) && ((now < deadline)); do
        left=$(printf '%d.%03d' $(((deadline - now) / 1000)) $(((deadline - now) % 1000)))
        if is_bench_server "$pid" \
            && curl -fs -o /dev/null --connect-timeout "$left" --max-time "$left" "http://127.0.0.1:$port/status"; then
            echo "GET /status -> 200"
            return 0
        fi
        sleep 0.2
    done
    echo "BookStack did not answer GET /status on 127.0.0.1:$port in $start_timeout s. See $work/bookstack.log." >&2
    stop_server || true
    return 1
}

# Keeps the exit code of the command, or 1 when BookStack does not stop.
finish() {
    local status=$?
    stop_server || status=1
    exit "$status"
}

stop_server
[ -d "$instance" ] || build_instance
php "$repo/scripts/demo/seed.php" "$instance" "$work/accounts.json"
(cd "$instance" && php artisan cache:clear > /dev/null)

# Until BookStack answers, a failure or a signal also stops it. After "run",
# the command ends, then BookStack stops.
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
start_server
echo "BookStack: http://127.0.0.1:$port, MCP URL: http://127.0.0.1:$port/mcp"
echo "Sign in as morgan.lee@example.com with the password in $work/accounts.json."
if [ "$action" = up ]; then
    trap - EXIT INT TERM
    exit 0
fi
DEMO_URL=http://127.0.0.1:$port DEMO_ACCOUNTS=$work/accounts.json "$@"
