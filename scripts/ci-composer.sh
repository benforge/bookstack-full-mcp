#!/usr/bin/env bash
# Install dependencies in a disposable copy of the harness or BookStack.
set -euo pipefail

case "${1:-}" in
    harness) production=() ;;
    host) production=(--no-dev) ;;
    *) echo "Usage: ci-composer.sh <harness|host>" >&2; exit 2 ;;
esac
case "${COMPOSER_RESOLUTION:-}" in
    locked) flags=() ;;
    lowest) flags=(--prefer-lowest --prefer-stable) ;;
    latest) flags=(--prefer-stable) ;;
    *) echo "Set COMPOSER_RESOLUTION to locked, lowest or latest." >&2; exit 2 ;;
esac

echo "Composer context: $1, resolution: $COMPOSER_RESOLUTION"
php --version
composer --version

if [ "$COMPOSER_RESOLUTION" = locked ]; then
    composer check-platform-reqs "${production[@]}" --lock
    composer install "${production[@]}" --no-interaction --no-progress
else
    if [ "$1" = host ]; then
        # --no-dev skips installation but update still solves require-dev.
        # Resolve the production host against the PHP and extensions of this job.
        php -r '
            $path = "composer.json";
            $manifest = json_decode(file_get_contents($path), false, flags: JSON_THROW_ON_ERROR);
            unset($manifest->{"require-dev"}, $manifest->config->platform);
            file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        '
    fi
    composer update "${production[@]}" "${flags[@]}" --no-interaction --no-progress
fi

composer check-platform-reqs "${production[@]}"
