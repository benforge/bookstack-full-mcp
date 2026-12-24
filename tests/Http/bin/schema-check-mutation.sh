#!/usr/bin/env bash
# Shows that the closed schema check of the tools is necessary.
#
# 1. Copies the installed module to a disposable folder and removes the
#    schema check from the copy only.
# 2. Puts the copy in place of the installed module and runs the schema
#    check of BookStackPathTest. It must fail.
# 3. Puts the original module back, checks that its file tree has the same
#    SHA-256 as before, and runs the same check again. It must pass.
#
# Run tests/Http/bin/setup.sh first, with the same environment.
#
# Usage: tests/Http/bin/schema-check-mutation.sh
#
# Environment:
#   HTTP_TEST_ROOT      Work folder of the instance (default /tmp/bookstack-full-mcp-http).
#   HTTP_TEST_PEST_PHP  PHP binary that runs Pest (default php).
set -euo pipefail

repo=$(cd "$(dirname "$0")/../../.." && pwd)
root=${HTTP_TEST_ROOT:-/tmp/bookstack-full-mcp-http}
pest_php=${HTTP_TEST_PEST_PHP:-php}
module="$root/instance/themes/bsfm-http-tests/modules/bookstack-full-mcp"
work="$root/run/schema-check-mutation"
original="$work/original"
mutant="$work/mutant"
target=src/Mcp/CatalogTool.php
check='$refusal = $this->refuseArguments($arguments);'
filter='refuses arguments outside the closed schema'

[ -d "$module" ] || { echo "No installed module in $module. Run setup.sh first." >&2; exit 2; }

tree_sha256() {
    (cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)
}

run_check() {
    (cd "$repo" && "$pest_php" vendor/bin/pest -c phpunit.http.xml --colors=never --filter "$filter" tests/Http/BookStackPathTest.php)
}

restore() {
    if [ -d "$original" ]; then
        rm -rf "$module"
        mv "$original" "$module"
    fi
}

rm -rf "$work"
mkdir -p "$work"
before=$(tree_sha256 "$module")
echo "Installed module tree SHA-256: $before"

cp -a "$module" "$mutant"
[ "$(grep -cF "$check" "$mutant/$target")" = 1 ] || { echo "The schema check is not found once in $target." >&2; exit 1; }
sed -i "s/\$refusal = \$this->refuseArguments(\$arguments);/\$refusal = null;/" "$mutant/$target"
# OPcache compares modification times in whole seconds. When the module was
# installed less than one second before, the changed file could get the same
# time as the original, and OPcache would keep the changed code after the
# restore. Give the changed file a time one minute before the original.
touch -m -d "@$(( $(stat -c %Y "$module/$target") - 60 ))" "$mutant/$target"
echo "Change in the disposable copy:"
diff -u "$module/$target" "$mutant/$target" --label "installed/$target" --label "copy/$target" || true

trap restore EXIT
mv "$module" "$original"
mv "$mutant" "$module"
# The PHP server revalidates its cached scripts after 2 seconds by default.
sleep 3

echo "== Without the schema check"
if run_check; then
    echo "The check passed without the schema check." >&2
    exit 1
fi

restore
trap - EXIT
after=$(tree_sha256 "$module")
echo "Restored module tree SHA-256: $after"
[ "$before" = "$after" ] || { echo "The restored module is not the installed module." >&2; exit 1; }
sleep 3

echo "== With the schema check"
run_check
rm -rf "$work"
echo "Red without the schema check, green after the restore."
