#!/usr/bin/env bash
set -euo pipefail

TMPDIR=$(cd -P -- "${TMPDIR:?Set TMPDIR to a private directory on disk}" && pwd -P)
export TMPDIR
work=$(mktemp -d "$TMPDIR/check-policy.XXXXXX")
trap 'find "$work" -depth -delete' EXIT
# The copies run outside Git, as in CI, also when TMPDIR is in a Git checkout.
# Git reads GIT_CEILING_DIRECTORIES as a list separated by ":".
if [[ "$work" == *:* ]]; then
    printf 'The work folder %s holds ":". Git reads GIT_CEILING_DIRECTORIES as a list separated by ":", so the copies can find a Git repository above it. Set TMPDIR to a folder without ":".\n' "$work" >&2
    exit 1
fi
export GIT_CEILING_DIRECTORIES="$work"
mkdir "$work/scripts"
ln -s "$PWD/vendor" "$work/vendor"
cp composer.json phpstan.neon phpinsights.php phpunit.xml phpunit.http.xml phpunit.mutation.xml "$work"
cp scripts/{check-source-bounds.php,check-line-coverage.php,check-markers.php,check-http.sh,check-policy.php,harness-lock.sh} "$work/scripts/"
failures=0

witness() {
    local file=$1 change=$2 diagnostic=$3 status=0
    sed "$change" "$file" > "$work/$file"
    (cd "$work" && env -u DB_DATABASE composer check) > "$work/output" 2>&1 || status=$?
    if [[ "$status" -eq 1 ]] && grep -Fq "$diagnostic" "$work/output"; then
        printf 'composer check rejected "%s" (exit %s).\n' "$diagnostic" "$status"
    else
        printf 'Expected "%s" (exit 1), got exit %s.\n' "$diagnostic" "$status" >&2
        tail -10 "$work/output" >&2
        failures=1
    fi
    cp "$file" "$work/$file"
}

# The unit report includes the full path of the source file in an XML attribute.
mkdir "$work/qa&dev"
TMPDIR="$work/qa&dev" php "$work/scripts/check-policy.php" || failures=1
witness scripts/check-line-coverage.php 's/if ($covered !== $executable)/if ($covered === 0)/' 'Coverage must require all executable lines'
witness scripts/check-line-coverage.php 's|/unit.xml|/missing.xml|' 'Missing unit coverage report'

witness phpstan.neon 's/level: 10/level: 5/' 'PHPStan level must be 10'
witness scripts/check-source-bounds.php 's/MAX_METHOD_LINES = 30/MAX_METHOD_LINES = 300/' 'MAX_METHOD_LINES must be at most 30'
witness scripts/check-line-coverage.php 's/if ($covered !== $executable)/if ($covered < $executable - 1)/' 'Coverage must require all executable lines'
witness scripts/check-line-coverage.php 's/^    if (\$covered !== \$executable) {$/    $executable = $covered;\n&/' 'Coverage must require all executable lines'
witness composer.json '/"@insights",/d' 'Missing required composer check step: @insights'
witness composer.json '/"@markers",/d' 'Missing required composer check step: @markers'
witness composer.json '/"@check-standalone",/d' 'Missing required composer check step: @check-standalone'
witness composer.json 's/scripts\/harness-lock.sh //' 'Required composer check command changed: @check'
witness composer.json 's/phpinsights analyse module src tests scripts --no-interaction/true/' 'Required composer check command changed: @insights'
witness composer.json '/"@php scripts\/link-testbench-vendor.php",/d' 'Required composer check command changed: @analyse'
for config in phpunit.xml phpunit.http.xml phpunit.mutation.xml; do
    witness "$config" 's/ failOnDeprecation="true"//' "$config must set failOnDeprecation=\"true\""
    witness "$config" 's/failOnDeprecation="true"/failOnDeprecation="false"/' "$config must set failOnDeprecation=\"true\""
done
exit "$failures"
