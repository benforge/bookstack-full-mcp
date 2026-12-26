#!/usr/bin/env bash
# Run from the repository root with the Composer HTTP bench settings.
set -euo pipefail

case "${1:-}" in
    success) expected=0 ;;
    failure) expected=27 ;;
    *) echo 'Usage: parallel-http.sh <success|failure>' >&2; exit 2 ;;
esac

export PROBE_CASE=$1 PROBE_PHP
PROBE_PHP=$(command -v php)
PROBE_WORK=$(mktemp -d "${HTTP_TEST_WORK:?Set HTTP_TEST_WORK}/parallel-probe.XXXXXX")
export PROBE_WORK
trap 'rm -rf -- "$PROBE_WORK"' EXIT

cat > "$PROBE_WORK/php" <<'PROBE'
#!/usr/bin/env bash
set -euo pipefail
if [[ " $* " == *' --coverage-clover '* ]]; then
    if [[ " $* " != *' --parallel '* || " $* " != *' --processes=4 '* ]]; then
        echo 'Expected four explicit Pest workers for unit coverage.' >&2
        exit 40
    fi
    exec "$PROBE_PHP" "$@"
fi
if [[ " $* " != *' -c phpunit.http.xml '* ]]; then
    exec "$PROBE_PHP" "$@"
fi
if [[ " $* " != *' --parallel '* || " $* " != *' --processes=2 '* ]]; then
    echo 'Expected two explicit Pest workers in each HTTP mode.' >&2
    exit 41
fi
mode=${HTTP_TEST_ROUTE_CACHE:?}
for worker in 1 2; do
    TEST_TOKEN="$worker" "$PROBE_PHP" -r '
        require "vendor/autoload.php";
        $fixtures = BookStackFullMcp\Tests\Http\Support\Fixtures::get();
        $instance = $fixtures->instancePath();
        $cached = $argv[1] === "1";
        if ($fixtures->routesCached() !== $cached
            || is_file($instance . "/bootstrap/cache/routes-v7.php") !== $cached) {
            fwrite(STDERR, "An HTTP worker has the wrong route cache state.\n");
            exit(1);
        }
        foreach (["storage", "bootstrap/cache", "public/uploads"] as $path) {
            $paths[] = realpath($instance . "/" . $path);
        }
        foreach ([$fixtures->baseUrl(), $fixtures->database()["name"], $instance, ...$paths,
            $fixtures->cimdClientId(), $fixtures->otherCimdClientId("untrusted_cimd"), $fixtures->otherCimdClientId("slow_cimd")] as $value) {
            if (!$value) {
                exit(1);
            }
            echo $value, PHP_EOL;
        }
    ' "$mode" > "$PROBE_WORK/$mode-$worker"
    url=$(head -n 1 "$PROBE_WORK/$mode-$worker")
    curl -fsS --max-time 3 "$url/status" >/dev/null
done
touch "$PROBE_WORK/active-$mode"
for _ in {1..100}; do
    [[ -f "$PROBE_WORK/active-$((1 - mode))" ]] && break
    sleep .1
done
if [[ ! -f "$PROBE_WORK/active-$((1 - mode))" ]]; then
    echo 'The HTTP modes did not overlap.' >&2
    exit 42
fi
if [[ $(sort -u "$PROBE_WORK/"[01]-[12] | wc -l) -ne 36 ]]; then
    echo 'HTTP workers share an instance resource.' >&2
    exit 43
fi
if [[ "$PROBE_CASE" == failure ]]; then
    if [[ "$mode" == 0 ]]; then
        echo 'Deliberate HTTP mode failure.' >&2
        exit 27
    fi
    exec "$PROBE_PHP" "$@" --filter='publishes the protected resource metadata'
fi
exec "$PROBE_PHP" "$@"
PROBE
chmod 700 "$PROBE_WORK/php"

status=0
HTTP_TEST_PEST_PHP="$PROBE_WORK/php" HTTP_TEST_PROCESSES=2 composer coverage || status=$?
if [[ "$status" -ne "$expected" ]]; then
    echo "Expected harness exit $expected, got $status." >&2
    exit 1
fi

for probe in "$PROBE_WORK/"[01]-[12]; do
    mapfile -t resources < "$probe"
    if curl -fsS --max-time 1 "${resources[0]}/status" >/dev/null 2>&1 || [[ -e "${resources[2]}" ]]; then
        echo 'A worker instance remained after the harness exited.' >&2
        exit 1
    fi
    "$PROBE_PHP" -r '
        $pdo = new PDO("mysql:host=" . getenv("DB_HOST") . ";port=" . getenv("DB_PORT"),
            getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
        $query = $pdo->prepare("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?");
        $query->execute([$argv[1]]);
        exit((int) $query->fetchColumn());
    ' "${resources[1]}"
done
echo "Parallel HTTP $1 passed. Harness exit: $status."
