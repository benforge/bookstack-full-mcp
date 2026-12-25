#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

work=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/coverage-harness.XXXXXX")
trap 'find "$work" -depth -delete' EXIT
mkdir "$work/src" "$work/http-0" "$work/http-1"

fixture() {
    local mode1=$1
    python3 - "$work" "$mode1" <<'PY'
import hashlib
import json
from pathlib import Path
import sys
import xml.etree.ElementTree as ET

work = Path(sys.argv[1])
source = work / "src" / "Example.php"
source.write_text("<?php\n" + "echo 'probe';\n" * 20)

root = ET.Element("coverage")
project = ET.SubElement(root, "project")
file = ET.SubElement(project, "file", name=str(source))
for number in range(2, 22):
    ET.SubElement(file, "line", type="stmt", num=str(number), count=str(int(number < 19)))
ET.ElementTree(root).write(work / "unit.xml")

for mode, lines in enumerate(([2, 19], [2, int(sys.argv[2])])):
    (work / f"http-{mode}" / "http-fixture").write_text(json.dumps({
        "Example.php": {"sha256": hashlib.sha256(source.read_bytes()).hexdigest(), "lines": lines},
    }))
PY
}

expect_result() {
    local expected_status=$1 expected_text=$2 status=0
    composer coverage:verify -- "$work" "$work/src" > "$work/output" 2>&1 || status=$?
    if [[ "$status" -ne "$expected_status" ]] || ! grep -Fq "$expected_text" "$work/output"; then
        printf 'Expected "%s" (exit %s), got exit %s.\n' "$expected_text" "$expected_status" "$status" >&2
        cat "$work/output" >&2
        return 1
    fi

    printf 'Coverage reported "%s" (exit %s).\n' "$expected_text" "$status"
}

fixture 20
expect_result 0 '19 / 20 executable lines covered'
fixture 19
expect_result 1 '18 / 20 executable lines covered'
unlink "$work/http-1/http-fixture"
expect_result 2 'Missing HTTP coverage for route cache mode 1'
fixture 20
printf '\n// stale coverage witness\n' >> "$work/src/Example.php"
expect_result 2 'HTTP coverage source differs: Example.php'
