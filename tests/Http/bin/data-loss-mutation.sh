#!/usr/bin/env bash
# Shows that the check of the module replacement fails when the module data
# is lost.
#
# 1. Copies the data folder of the module (settings and encryption key) to a
#    disposable folder.
# 2. Runs the replacement check of UpgradeTest with a "php" command that
#    removes the data folder before the install step of the module, as a
#    replacement that loses the data would. The check must fail.
# 3. Puts the data folder back, checks that its files have the same SHA-256
#    as before, and runs the same check again. It must pass.
#
# Run tests/Http/bin/setup.sh first, with the same environment, for example:
#   tests/Http/bin/run-installed.sh 0 -- tests/Http/bin/data-loss-mutation.sh
#
# Usage: tests/Http/bin/data-loss-mutation.sh
#
# Environment:
#   HTTP_TEST_ROOT      Work folder of the instance (default /tmp/bookstack-full-mcp-http).
#   HTTP_TEST_PEST_PHP  PHP binary that runs Pest (default php).
set -euo pipefail

repo=$(cd "$(dirname "$0")/../../.." && pwd)
root=${HTTP_TEST_ROOT:-/tmp/bookstack-full-mcp-http}
pest_php=${HTTP_TEST_PEST_PHP:-php}
data="$root/instance/storage/bookstack-full-mcp"
work="$root/run/data-loss-mutation"
saved="$work/data"
filter='keeps the settings, the keys and the grants'

[ -d "$data" ] || { echo "No module data in $data. Run setup.sh first." >&2; exit 2; }

tree_sha256() {
    (cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)
}

run_check() {
    (cd "$repo" && "$pest_php" vendor/bin/pest -c phpunit.http.xml --colors=never --filter "$filter" tests/Http/UpgradeTest.php)
}

restore() {
    if [ -d "$saved" ]; then
        rm -rf "$data"
        mv "$saved" "$data"
    fi
}

rm -rf "$work"
mkdir -p "$work/bin"
before=$(tree_sha256 "$data")
echo "Module data tree SHA-256: $before"
cp -a "$data" "$saved"

# The "php" command of reinstall-module.sh. Before the install step of the
# module, it removes the data folder. Other commands go to the real php.
cat > "$work/bin/php" <<EOF
#!/usr/bin/env bash
if [ "\$*" = 'artisan bookstack-full-mcp:install' ]; then
    rm -rf -- $(printf '%q' "$data")
    echo 'Mutation: removed the module data folder.'
fi
exec $(printf '%q' "$(command -v php)") "\$@"
EOF
chmod 755 "$work/bin/php"

trap restore EXIT
echo "== With the module data lost in the replacement"
if PATH="$work/bin:$PATH" run_check; then
    echo "The check passed with lost module data." >&2
    exit 1
fi

restore
trap - EXIT
after=$(tree_sha256 "$data")
echo "Restored module data tree SHA-256: $after"
[ "$before" = "$after" ] || { echo "The restored data is not the data of the install." >&2; exit 1; }

echo "== With the module data kept"
run_check
rm -rf "$work"
echo "Red when the module data is lost, green when it is kept."
