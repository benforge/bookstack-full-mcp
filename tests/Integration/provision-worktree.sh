#!/usr/bin/env bash
set -euo pipefail

if [[ -e vendor || -L vendor ]]; then
    echo 'Run this test from a worktree without vendor/.' >&2
    exit 1
fi

lock_checksum=$(sha256sum composer.lock)

for run in 1 2; do
    bash scripts/provision-worktree.sh </dev/null
    test -f vendor/autoload.php
    test -x vendor/bin/pest
    sha256sum --check <<< "$lock_checksum"
    printf 'Provisioning run %s passed.\n' "$run"
done

stub_dir=$(mktemp -d .provision-test.XXXXXX)
trap 'rm -f -- "$stub_dir/composer"; rmdir -- "$stub_dir"' EXIT
printf '#!/usr/bin/env bash\nexit 42\n' > "$stub_dir/composer"
chmod +x "$stub_dir/composer"

status=0
PATH="$PWD/$stub_dir:$PATH" bash scripts/provision-worktree.sh </dev/null || status=$?
if [[ "$status" -ne 42 ]]; then
    printf 'Expected Composer exit code 42, got %s.\n' "$status" >&2
    exit 1
fi
echo 'Composer failure propagation passed.'
