#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

scratch=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/source-bounds.XXXXXX")
trap 'find "$scratch" -depth -delete' EXIT
fixtures="$scratch/src"
mkdir "$fixtures"

print_result() {
    local expected=$1 status=0
    composer bounds -- "$fixtures" > "$scratch/output" 2>&1 || status=$?
    if [[ -z "$expected" && "$status" -eq 0 ]]; then
        echo 'Bounds accepted the exact limits.'
    elif [[ -n "$expected" && "$status" -eq 1 ]] && grep -Fq "$expected" "$scratch/output"; then
        printf 'Bounds rejected %s (exit %s).\n' "$expected" "$status"
    else
        printf 'Unexpected bounds result for %s (exit %s).\n' "${expected:-exact limits}" "$status" >&2
        cat "$scratch/output" >&2
        return 1
    fi
}

emit_method() {
    local name=$1 branches=$2
    printf '    public function %s(int $input): int\n    {\n' "$name"
    local branch
    for (( branch = 1; branch <= branches; ++branch )); do
        printf '        if ($input === %d) { return %d; }\n' "$branch" "$branch"
    done
    printf '        return 0;\n    }\n'
}

emit_class() {
    local branches=$1 trailing_lines=$2
    printf '<?php\n\nfinal class Probe\n{\n'
    emit_method route "$branches"
    emit_method fallback 0
    for (( line = 0; line < trailing_lines; ++line )); do
        echo
    done
    echo '}'
}

{
    printf '<?php\n\nfinal class Probe\n{\n'
    emit_method route 7
    emit_method fallback 0
    printf '    public function thirtyLines(): int\n    {\n'
    for (( line = 0; line < 26; ++line )); do echo; done
    printf '        return 0;\n    }\n'
    for (( line = 0; line < 202; ++line )); do echo; done
    echo '}'
} > "$fixtures/Probe.php"
print_result ''

emit_class 8 0 > "$fixtures/Probe.php"
print_result 'Probe.php::route has complexity 9 (maximum 8)'

{
    printf '<?php\n\nfinal class Probe\n{\n'
    emit_method route 5
    emit_method fallback 4
    echo '}'
} > "$fixtures/Probe.php"
print_result 'Probe.php has average method complexity 5.50 (maximum 5)'

{
    printf '<?php\n\nfinal class Probe\n{\n'
    printf '    public function thirtyOneLines(): int\n    {\n'
    for (( line = 0; line < 27; ++line )); do echo; done
    printf '        return 0;\n    }\n}\n'
} > "$fixtures/Probe.php"
print_result 'Probe.php::thirtyOneLines has 31 lines (maximum 30)'

emit_class 0 240 > "$fixtures/Probe.php"
print_result 'Probe.php has 251 lines (maximum 250)'
