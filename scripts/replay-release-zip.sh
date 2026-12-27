#!/usr/bin/env bash
# Replay the checks of a kept release ZIP with the suites of this checkout.
# Usage: scripts/replay-release-zip.sh ZIP_FOLDER EXPECTED_GIT_SHA EXPECTED_ZIP_SHA256
# ZIP_FOLDER holds the ZIP, SHA256SUMS and release.json of one build.
# The checkout must be clean and at EXPECTED_GIT_SHA. The script refuses another
# Git SHA, a checkout with changes and another ZIP before the suites.
set -euo pipefail

if [ "$#" -ne 3 ]; then
    echo "Usage: $0 ZIP_FOLDER EXPECTED_GIT_SHA EXPECTED_ZIP_SHA256" >&2
    exit 2
fi
kept=$1
git_sha=$2
zip_sha256=$3

checkout=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)
kept=$(cd "$kept" && pwd -P)
fail() { echo "Refused: $*" >&2; exit 1; }
[ "$(git -C "$checkout" rev-parse HEAD)" = "$git_sha" ] || fail "the checkout is not at $git_sha."
changes=$(git -C "$checkout" status --porcelain) || fail "Git cannot read the state of the checkout."
[ -z "$changes" ] || fail "the checkout has changes."

cd "$kept"
sha256sum -c SHA256SUMS
[ "$(wc -l < SHA256SUMS)" -eq 1 ] || fail "SHA256SUMS must list one file."
read -r sum name < SHA256SUMS
[ "$sum" = "$zip_sha256" ] || fail "the ZIP does not match the expected SHA-256 $zip_sha256."
[ "$name" = "${name##*/}" ] || fail "the ZIP must be in the folder of SHA256SUMS."
zip=$kept/$name
manifest=$(php -r '$r = json_decode(file_get_contents("release.json"), true, 512, JSON_THROW_ON_ERROR);
    echo $r["git_sha"], " ", $r["zip"], " ", $r["zip_sha256"];')
[ "$manifest" = "$git_sha $name $sum" ] || fail "release.json does not match: $manifest."
cat release.json
php "$checkout/scripts/check-module-zip.php" "$zip"

# tests/Http/bin/setup.sh refuses the ZIP if its SHA-256 is not the SHA-256 of the checked manifest.
suite=(env "HTTP_TEST_MODULE_ZIP=$zip" "HTTP_TEST_MODULE_ZIP_SHA256=$sum"
    "$checkout/tests/Http/bin/run-installed.sh")
"${suite[@]}" 0
"${suite[@]}" 1
"${suite[@]}" 0 -- tests/Http/bin/data-loss-mutation.sh
sha256sum -c SHA256SUMS
echo "Replay passed on $zip ($sum)."
