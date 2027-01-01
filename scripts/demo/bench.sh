#!/usr/bin/env bash
# Starts or stops the BookStack instance of the demonstration films.
#
# Usage:
#   scripts/demo/bench.sh up <work-folder>     builds the instance when it is missing,
#                                              recreates the demonstration data, and
#                                              starts BookStack on 127.0.0.1
#   scripts/demo/bench.sh down <work-folder>   stops BookStack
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
set -euo pipefail

case "${1:-}" in
    up | down) action=$1 ;;
    *) echo "Usage: bench.sh <up|down> <work-folder>" >&2; exit 2 ;;
esac
[ -n "${2:-}" ] || { echo "Usage: bench.sh <up|down> <work-folder>" >&2; exit 2; }
mkdir -p -m 700 "$2"
work=$(cd "$2" && pwd -P)
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
instance=$work/instance
pid_file=$work/bookstack.pid

stop_server() {
    [ -f "$pid_file" ] || return 0
    local pid
    pid=$(cat "$pid_file")
    if tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null | grep -qF -- "-S 127.0.0.1:"; then
        kill -TERM "$pid"
        for _ in $(seq 1 50); do
            kill -0 "$pid" 2>/dev/null || break
            sleep 0.1
        done
    fi
    rm -f "$pid_file"
}

if [ "$action" = down ]; then
    stop_server
    echo "BookStack stopped."
    exit 0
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

stop_server
[ -d "$instance" ] || build_instance
php "$repo/scripts/demo/seed.php" "$instance" "$work/accounts.json"
(cd "$instance" && php artisan cache:clear > /dev/null)

(cd "$instance/public" && PHP_CLI_SERVER_WORKERS=4 exec nohup php -S "127.0.0.1:$port" \
    "$instance/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php" \
    > "$work/bookstack.log" 2>&1) &
echo $! > "$pid_file"
for _ in $(seq 1 100); do
    curl -fs -o /dev/null "http://127.0.0.1:$port/status" && break
    sleep 0.2
done
curl -fsS -o /dev/null -w "GET /status -> %{http_code}\n" "http://127.0.0.1:$port/status"
echo "BookStack: http://127.0.0.1:$port, MCP URL: http://127.0.0.1:$port/mcp"
echo "Sign in as morgan.lee@example.com with the password in $work/accounts.json."
