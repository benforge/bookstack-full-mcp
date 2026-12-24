#!/usr/bin/env bash
# Runs the official MCP conformance suite against the installed module in one
# profile, then gives the verdict of each scenario (tests/Conformance/profiles.json).
#
# Run it on a ready instance through the runner of the installed module, which
# stops the relay and removes the folder at the end:
#
#   CONFORMANCE_PROFILE=2026-07-28 tests/Http/bin/run-installed.sh 0 -- tests/Conformance/bin/run.sh
#
# 1. Gets an access token with the read scope for the test account "writer",
#    through the OAuth flow of the module. The token stays in a private file.
# 2. Starts a relay that adds this token to each request, because the suite
#    sends no token in server mode. The relay keeps the other headers.
# 3. Runs each scenario that profiles.json runs for the profile, one at a time,
#    in the server leg and in the authorization server leg. Records the exit
#    code of each run in <leg>.codes, one "<scenario> <code>" per line, and its
#    output in <leg>-<scenario>.log.
# 4. Gives the verdict of each scenario that the suite lists for the profile,
#    from its report, its exit code and its output.
#
# Environment:
#   CONFORMANCE_PROFILE  2026-07-28, 2025-11-25 or 2025-06-18. Required.
#   CONFORMANCE_SUITE    Path of the suite CLI. Defaults to the pinned suite.
#   CONFORMANCE_PORT     Port of the relay on 127.0.0.1 (default 8046).
#   HTTP_TEST_ROOT, HTTP_TEST_FIXTURES
#                        Set by tests/Http/bin/run-installed.sh.
#
# The exit code is 0 when each scenario gives its expected verdict, 1 when a
# control fails, and 2 for a usage error.
set -euo pipefail

repo=$(cd "$(dirname "$0")/../../.." && pwd)
bin="$repo/tests/Conformance/bin"
suite=${CONFORMANCE_SUITE:-"$repo/tests/Conformance/node_modules/.bin/conformance"}
profile=${CONFORMANCE_PROFILE:-}
port=${CONFORMANCE_PORT:-8046}

case "$profile" in
    2026-07-28 | 2025-11-25 | 2025-06-18) ;;
    *) echo "Set CONFORMANCE_PROFILE to 2026-07-28, 2025-11-25 or 2025-06-18." >&2; exit 2 ;;
esac
[ -x "$suite" ] || { echo "Run npm ci --ignore-scripts in tests/Conformance first." >&2; exit 2; }
[ -n "${HTTP_TEST_ROOT:-}" ] && [ -f "${HTTP_TEST_FIXTURES:-}" ] \
    || { echo "Run this script with tests/Http/bin/run-installed.sh." >&2; exit 2; }

out="$HTTP_TEST_ROOT/conformance"
mkdir -m 700 "$out"
base=$(php -r 'echo json_decode((string) file_get_contents(getenv("HTTP_TEST_FIXTURES")), true)["base_url"];')

php "$bin/token.php" "$HTTP_TEST_ROOT/run/conformance-token"
CONFORMANCE_UPSTREAM=$base CONFORMANCE_TOKEN_FILE="$HTTP_TEST_ROOT/run/conformance-token" PHP_CLI_SERVER_WORKERS=4 \
    php -S "127.0.0.1:$port" "$bin/relay.php" > "$HTTP_TEST_ROOT/run/relay.log" 2>&1 &
relay="http://127.0.0.1:$port"
for _ in $(seq 1 50); do
    if curl -fs -o /dev/null "$relay/status"; then
        break
    fi
    sleep 0.2
done
curl -sS -o /dev/null -w "Relay GET /status -> %{http_code}\n" "$relay/status"

printf "Suite: @modelcontextprotocol/conformance %s, Node.js %s\n" "$("$suite" --version)" "$(node --version)"
echo "Profile: $profile"

# The scenarios that profiles.json runs in one leg of the profile.
scenarios() {
    php -r '
        $profiles = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        echo implode("\n", array_keys($profiles[$argv[2]][$argv[3]]["run"])), "\n";
    ' "$repo/tests/Conformance/profiles.json" "$profile" "$1"
}

for leg in server authorization; do
    if ! "$suite" list "--$leg" --spec-version "$profile" > "$out/$leg.list" 2> "$out/$leg-list.log"; then
        # Treat that leg as unknown, even if the command printed a partial list.
        : > "$out/$leg.list"
    fi
    mkdir "$out/$leg"
    url="$relay/mcp"
    [ "$leg" = server ] || url=$base
    while read -r scenario; do
        status=0
        "$suite" "$leg" --url "$url" --scenario "$scenario" --spec-version "$profile" -o "$out/$leg" \
            > "$out/$leg-$scenario.log" 2>&1 || status=$?
        echo "Ran $leg scenario $scenario: exit code $status"
        echo "$scenario $status" >> "$out/$leg.codes"
    done < <(scenarios "$leg")
done

php "$bin/verdict.php" "$profile" "$out"
