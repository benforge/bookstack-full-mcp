#!/usr/bin/env bash
# Builds one disposable BookStack instance for the HTTP checks, installs the
# module and seeds test accounts, clients and content.
#
# Usage: tests/Http/bin/setup.sh [--without-module]
#
# The instance, its scripts and Composer use the first "php" of PATH. Put the
# PHP version to check first in PATH. Pest can run on another PHP version.
#
# Environment:
#   HTTP_TEST_BOOKSTACK     BookStack (see tests/Fixtures/bookstack-api.json) with its production dependencies
#                           (default /tmp/bookstack-full-mcp-http/bookstack-base).
#   HTTP_TEST_ROOT          Work folder outside the repository (default /tmp/bookstack-full-mcp-http).
#   HTTP_TEST_PORT          HTTP port of the instance (default 8044).
#   HTTP_TEST_CIMD_PORT     HTTPS port of the client metadata server (default 8444).
#   HTTP_TEST_CIMD_UNTRUSTED_PORT
#                           HTTPS port of a second metadata server, on an allowed
#                           origin, whose certificate the instance does not trust
#                           (default 8445).
#   HTTP_TEST_CIMD_SLOW_PORT
#                           HTTPS port of a third metadata server, on an allowed
#                           origin, whose TCP connection and TLS handshake end late
#                           (default 8446).
#   Set a port to 0 to let the operating system choose a free port.
#   HTTP_TEST_ROUTE_CACHE   Set to 1 to cache the routes before the server starts.
#   HTTP_TEST_MODULE_ZIP    Module ZIP to install, for example the release ZIP of
#                           scripts/build-release.php. By default, setup.sh builds
#                           the module for the instance.
#   HTTP_TEST_MODULE_ZIP_SHA256
#                           Expected SHA-256 of HTTP_TEST_MODULE_ZIP. When the ZIP has
#                           another SHA-256, setup.sh stops before it changes anything.
#   HTTP_TEST_TABLE_PREFIX  Table prefix of the instance (default bsfm_http_). Only the
#                           tables with this prefix are dropped, so other tables of the
#                           schema stay as they are.
#   DB_HOST, DB_PORT        MySQL server of the test schema (default 127.0.0.1 and 3306).
#   DB_DATABASE, DB_USERNAME
#                           Test schema and its account. Required.
#   DB_PASSWORD             Password of the test schema. Required. It is read from the
#                           environment only and is never written to a file.
set -euo pipefail

with_module=1
case "${1:-}" in
    '') ;;
    --without-module) with_module=0 ;;
    *) echo "Usage: setup.sh [--without-module]" >&2; exit 2 ;;
esac

repo=$(cd "$(dirname "$0")/../../.." && pwd)
bin="$repo/tests/Http/bin"
root=${HTTP_TEST_ROOT:-/tmp/bookstack-full-mcp-http}
base=${HTTP_TEST_BOOKSTACK:-$root/bookstack-base}
port=${HTTP_TEST_PORT:-8044}
cimd_port=${HTTP_TEST_CIMD_PORT:-8444}
untrusted_port=${HTTP_TEST_CIMD_UNTRUSTED_PORT:-8445}
slow_port=${HTTP_TEST_CIMD_SLOW_PORT:-8446}
prefix=${HTTP_TEST_TABLE_PREFIX:-bsfm_http_}
instance="$root/instance"
run="$root/run"
build="$root/build"

export DB_HOST=${DB_HOST:-127.0.0.1}
export DB_PORT=${DB_PORT:-3306}
export DB_TABLE_PREFIX=$prefix

for variable in DB_DATABASE DB_USERNAME DB_PASSWORD; do
    [ -n "${!variable:-}" ] || { echo "$variable is not set." >&2; exit 2; }
done
export DB_DATABASE DB_USERNAME
[ -f "$base/vendor/autoload.php" ] || { echo "Install BookStack in $base first. See tests/Fixtures/bookstack-api.json." >&2; exit 2; }

module_zip=${HTTP_TEST_MODULE_ZIP:-}
if [ "$with_module" = 1 ] && [ -n "$module_zip" ]; then
    [ -f "$module_zip" ] || { echo "No module ZIP at $module_zip." >&2; exit 2; }
    module_zip="$(cd "$(dirname "$module_zip")" && pwd -P)/$(basename "$module_zip")"
    zip_sha256=$(sha256sum "$module_zip" | cut -d' ' -f1)
    if [ -n "${HTTP_TEST_MODULE_ZIP_SHA256:-}" ] && [ "$zip_sha256" != "$HTTP_TEST_MODULE_ZIP_SHA256" ]; then
        echo "The module ZIP $(basename "$module_zip") does not have the expected SHA-256." >&2
        exit 2
    fi
    echo "Module ZIP: $(basename "$module_zip"), SHA-256 $zip_sha256"
fi

stop_pid() {
    if [ -f "$1" ]; then
        kill "$(cat "$1")" 2>/dev/null || true
        rm -f "$1"
    fi
}

mkdir -p "$run"
chmod 700 "$run"
stop_pid "$run/bookstack.pid"
stop_pid "$run/cimd.pid"
stop_pid "$run/cimd-untrusted.pid"
stop_pid "$run/cimd-slow.pid"
rm -f "$run/fixtures.json" "$run/install.json" "$run/cimd-transfers.jsonl" "$run/cimd-untrusted-transfers.jsonl" \
    "$run/cimd-slow-transfers.jsonl" "$run/cimd-slow.trigger"

rm -rf "$instance"
cp -a "$base" "$instance"
rm -rf "$instance/.git"

# A self-signed certificate for the client metadata server. Only the PHP
# server of the instance trusts it, through curl.cainfo.
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=127.0.0.1' \
    -addext 'subjectAltName=IP:127.0.0.1' \
    -keyout "$run/cimd-key.pem" -out "$run/cimd-cert.pem" 2>/dev/null
chmod 600 "$run/cimd-key.pem"

# Another self-signed certificate, valid for the same address. Nothing trusts it.
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=127.0.0.1' \
    -addext 'subjectAltName=IP:127.0.0.1' \
    -keyout "$run/cimd-untrusted-key.pem" -out "$run/cimd-untrusted-cert.pem" 2>/dev/null
chmod 600 "$run/cimd-untrusted-key.pem"

nohup php "$bin/cimd-server.php" "$cimd_port" "$run/cimd-cert.pem" "$run/cimd-key.pem" "$run/cimd-transfers.jsonl" \
    > "$run/cimd.log" 2>&1 &
echo $! > "$run/cimd.pid"

nohup php "$bin/cimd-server.php" "$untrusted_port" "$run/cimd-untrusted-cert.pem" "$run/cimd-untrusted-key.pem" \
    "$run/cimd-untrusted-transfers.jsonl" > "$run/cimd-untrusted.log" 2>&1 &
echo $! > "$run/cimd-untrusted.pid"

nohup php "$bin/cimd-slow-server.php" "$slow_port" "$run/cimd-cert.pem" "$run/cimd-key.pem" "$run/cimd-slow.trigger" \
    "$run/cimd-slow-transfers.jsonl" > "$run/cimd-slow.log" 2>&1 &
echo $! > "$run/cimd-slow.pid"

(cd "$instance/public" && PHP_CLI_SERVER_WORKERS=4 exec nohup php \
    -d "curl.cainfo=$run/cimd-cert.pem" -d "openssl.cafile=$run/cimd-cert.pem" \
    -S "127.0.0.1:$port" "$instance/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php" \
    > "$run/bookstack.log" 2>&1) &
echo $! > "$run/bookstack.pid"

bound_port() {
    local log=$1 pid=$2 bound
    for _ in {1..100}; do
        bound=$(sed -nE 's/.*127\.0\.0\.1:([0-9]+)(\) started)?$/\1/p' "$log" | head -n 1)
        if [[ -n "$bound" ]]; then
            printf '%s\n' "$bound"
            return
        fi
        kill -0 "$pid" 2>/dev/null || break
        sleep .1
    done
    cat "$log" >&2
    return 1
}

port=$(bound_port "$run/bookstack.log" "$(cat "$run/bookstack.pid")")
cimd_port=$(bound_port "$run/cimd.log" "$(cat "$run/cimd.pid")")
untrusted_port=$(bound_port "$run/cimd-untrusted.log" "$(cat "$run/cimd-untrusted.pid")")
slow_port=$(bound_port "$run/cimd-slow.log" "$(cat "$run/cimd-slow.pid")")

# Every client of the checks calls the API from 127.0.0.1. BookStack counts
# these calls in one bucket, so the instance allows many more than the default.
# The recycle bin keeps the deleted pages for one day, longer than one run.
# With FILE_UPLOAD_SIZE_LIMIT=1, BookStack accepts an attachment file or a
# gallery image of up to 1,024,000 bytes, below the 1,048,576-byte limit of
# the module, so the checks reach both limits. It keeps a base64 image in the
# HTML of a page up to 1,000,000 decoded bytes, and removes a larger one
# without an error.
cat > "$instance/.env" <<EOF
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));')
APP_URL=http://127.0.0.1:$port
APP_THEME=bsfm-http-tests
DB_HOST=$DB_HOST
DB_PORT=$DB_PORT
DB_DATABASE=$DB_DATABASE
DB_USERNAME=$DB_USERNAME
DB_TABLE_PREFIX=$prefix
MAIL_DRIVER=log
CACHE_DRIVER=file
SESSION_DRIVER=file
API_REQUESTS_PER_MIN=100000
RECYCLE_BIN_LIFETIME=1
FILE_UPLOAD_SIZE_LIMIT=1
EOF

mkdir -p "$instance/themes/bsfm-http-tests"
cp "$bin/theme-functions.php" "$instance/themes/bsfm-http-tests/functions.php"

php "$bin/drop-tables.php" "$prefix"

cd "$instance"
php artisan migrate --force

if [ "$with_module" = 1 ]; then
    zip_file=$module_zip
    if [ -z "$zip_file" ]; then
        rm -rf "$build"
        php "$repo/scripts/build-module.php" "$instance" "$build/bookstack-full-mcp"
        zip_file="$run/bookstack-full-mcp.zip"
        rm -f "$zip_file"
        php "$repo/scripts/zip-folder.php" "$build/bookstack-full-mcp" "$zip_file"
    fi
    php "$repo/scripts/check-module-zip.php" "$zip_file"

    # The installer asks to confirm the install of a local file.
    printf 'yes\n' | php artisan bookstack:install-module "$zip_file"
    # Check the module packages against the real platform of the instance.
    (cd "$instance/themes/bsfm-http-tests/modules/bookstack-full-mcp" && composer check-platform-reqs --no-dev)
    tables_before=$(php "$bin/drop-tables.php" "$prefix" --list-module-tables)
    first_install=$(php artisan bookstack-full-mcp:install)
    php "$bin/write-settings.php" "$instance" "https://127.0.0.1:$cimd_port" "https://127.0.0.1:$untrusted_port" \
        "https://127.0.0.1:$slow_port"
    second_install=$(php artisan bookstack-full-mcp:install)

    php -r '
        [, $output, $tables, $first, $second, $zip, $lock] = $argv;
        $data = [
            "tables_before_install" => json_decode($tables, true, flags: JSON_THROW_ON_ERROR),
            "first_install" => $first,
            "second_install" => $second,
            "module_zip" => $zip,
            "base_lock_sha256" => hash_file("sha256", $lock),
        ];
        file_put_contents($output, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    ' "$run/install.json" "$tables_before" "$first_install" "$second_install" "$zip_file" "$base/composer.lock"

    printf '%s\n%s\n' "$first_install" "$second_install"
fi

php artisan bookstack:regenerate-permissions >/dev/null

php "$bin/seed-token.php" "$instance" "$run/admin-token.json"

if [ "${HTTP_TEST_ROUTE_CACHE:-0}" = 1 ]; then
    php artisan route:cache
fi

for _ in $(seq 1 50); do
    if curl -fs -o /dev/null "http://127.0.0.1:$port/status"; then
        break
    fi
    sleep 0.2
done

curl -sS -o /dev/null -w "GET /status -> %{http_code}\n" "http://127.0.0.1:$port/status"
php -r 'echo "Instance PHP: ", PHP_VERSION, " (", PHP_OS_FAMILY, ")\n";'

php "$bin/seed-content.php" "http://127.0.0.1:$port" "$run/admin-token.json" "$run/fixtures.json" \
    "https://127.0.0.1:$cimd_port" "$instance" "$run" "${HTTP_TEST_ROUTE_CACHE:-0}" "https://127.0.0.1:$untrusted_port" \
    "https://127.0.0.1:$slow_port"

for account in writer second reader owner source destination historian reviewer recycler rolemanager rolemember auditor settings restrictions importer importview usermanager userlosing userself userdenied; do
    php "$bin/seed-token.php" "$instance" "$run/$account-token.json" "http-$account@example.test"
done

echo "Instance ready: module=$with_module route_cache=${HTTP_TEST_ROUTE_CACHE:-0} url=http://127.0.0.1:$port"
