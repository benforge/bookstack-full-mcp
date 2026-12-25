#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

probe=
output=$(mktemp "${TMPDIR:?Set TMPDIR to a private directory on disk}/architecture-harness.XXXXXX")
cleanup() {
    if [[ -n "$probe" ]]; then
        rm -f "$probe"
    fi
    rm -f "$output"
}
trap cleanup EXIT

reject_dependency() {
    local source=$1 target=$2 rule=$3 status=0
    local fixture="src/$source/HarnessArchitectureProbe.php"
    if [[ -e "$fixture" ]]; then
        echo "$fixture already exists." >&2
        return 2
    fi
    probe=$fixture
    cat > "$probe" <<PHP
<?php

declare(strict_types=1);

namespace BookStackFullMcp\\$source;

final class HarnessArchitectureProbe
{
    public function __construct(public readonly \\BookStackFullMcp\\$target \$dependency)
    {
    }
}
PHP
    php vendor/bin/pest --colors=never --filter="$rule" > "$output" 2>&1 || status=$?
    rm -f "$probe"
    probe=
    local diagnostic="Expecting 'BookStackFullMcp\\$source' not to use 'BookStackFullMcp\\${target%%\\*}'."
    if [[ "$status" -ne 1 ]] || ! grep -Fq "$diagnostic" "$output"; then
        printf 'Expected %s to reject %s (exit %s).\n' "$rule" "$target" "$status" >&2
        cat "$output" >&2
        return 1
    fi
    printf '%s rejected %s (exit %s).\n' "$rule" "$target" "$status"
}

failures=0
reject_dependency OAuth 'Mcp\Catalog' 'OAuth is independent of the MCP server' || failures=1
reject_dependency Tools 'Http\McpController' 'Tools do not depend on HTTP adapters' || failures=1
reject_dependency BookStack 'OAuth\Scopes' 'BookStack routing does not depend on OAuth' || failures=1
reject_dependency Mcp 'Console\InstallCommand' 'The MCP server does not depend on installation' || failures=1
exit "$failures"
