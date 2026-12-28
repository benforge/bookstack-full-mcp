#!/usr/bin/env bash
# Collect coverage in PHP processes on the disposable BookStack host.
set -euo pipefail

# The optimizer can remove the jump for a continue statement before PCOV sees it.
exec "$BSFM_COVERAGE_PHP" -d opcache.revalidate_freq=0 -d opcache.optimization_level=0 \
    -d pcov.enabled=1 -d "pcov.directory=$HTTP_TEST_WORK" \
    -d 'pcov.exclude=~^(?!.*(?:modules|build)/bookstack-full-mcp/src/).*~' \
    -d "auto_prepend_file=$BSFM_COVERAGE_COLLECTOR" "$@"
