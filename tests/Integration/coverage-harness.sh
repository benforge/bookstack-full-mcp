#!/usr/bin/env bash
# Run in a disposable copy after composer install.
set -euo pipefail

work=$(mktemp -d "${TMPDIR:?Set TMPDIR to a private directory on disk}/coverage-harness.XXXXXX")
trap 'find "$work" -depth -delete' EXIT
mkdir "$work/src" "$work/http-0" "$work/http-1"

fixture() {
    local scenario=$1
    # Remove the source files of the previous scenario.
    find "$work/src" -mindepth 1 -delete
    python3 - "$work" "$scenario" <<'PY'
import hashlib
import json
from pathlib import Path
import sys
import xml.etree.ElementTree as ET

work = Path(sys.argv[1])
scenario = sys.argv[2]
if scenario.startswith("branch-"):
    files = {"Example.php": range(2, 7)}
    unit_hits = set()
    http_hits = ([2], {"branch-hit": [4, 5], "branch-missed": [], "branch-subset": [4]}[scenario])
elif scenario in ("partial", "complete"):
    # Give each report one exclusive hit. Keep the files and lines out of order.
    files = {"Example.php": [6, 3, 5, 2, 4], "Auth/Token.php": [12, 14, 13, 15, 20]}
    unit_hits = {3}
    http_hits = ([4], [15])
else:
    files = {"Example.php": range(2, 102)}
    unit_hits = range(2, 100)
    http_hits = ([2, 100], [2, 101] if scenario == "union" else [2])

root = ET.Element("coverage")
project = ET.SubElement(root, "project")
reports = [{}, {}]
for path, numbers in files.items():
    source = work / "src" / path
    source.parent.mkdir(exist_ok=True)
    if scenario.startswith("branch-"):
        source.write_text("""<?php
$value = time();
return [
    abs($value),
    strval($value),
];
""")
    else:
        source.write_text("<?php\n" + "".join(
            "echo 'probe';\n" if n in numbers else "\n" for n in range(2, max(numbers) + 1)
        ))
    file = ET.SubElement(project, "file", name=str(source))
    for number in numbers:
        if scenario == "branch-subset" and number == 5:
            continue
        hit = scenario == "complete" or number in unit_hits
        ET.SubElement(file, "line", type="stmt", num=str(number), count=str(int(hit)))
    for report, hits in zip(reports, http_hits):
        report[path] = {
            "sha256": hashlib.sha256(source.read_bytes()).hexdigest(),
            "lines": [n for n in hits if n in numbers],
        }

ET.ElementTree(root).write(work / "unit.xml")
for mode, report in enumerate(reports):
    (work / f"http-{mode}" / "http-fixture").write_text(json.dumps(report))
PY
}

expect_result() {
    local expected_status=$1 expected_text=$2 status=0
    php scripts/check-line-coverage.php "$work" "$work/src" > "$work/output" 2>&1 || status=$?
    if [[ "$status" -ne "$expected_status" ]] || ! grep -Fq "$expected_text" "$work/output"; then
        printf 'Expected "%s" (exit %s), got exit %s.\n' "$expected_text" "$expected_status" "$status" >&2
        cat "$work/output" >&2
        return 1
    fi

    printf 'Coverage reported "%s" (exit %s).\n' "$expected_text" "$status"
}

fixture union
expect_result 0 '100 / 100 executable lines covered'
fixture one-missing
expect_result 1 'Uncovered: Example.php: 101'
COVERAGE_REFERENCE=measure expect_result 1 '99 / 100 executable lines covered'
unlink "$work/http-1/http-fixture"
expect_result 2 'Missing HTTP coverage for route cache mode 1'
fixture union
printf '\n// stale coverage witness\n' >> "$work/src/Example.php"
expect_result 2 'HTTP coverage source differs: Example.php'

fixture branch-missed
expect_result 1 '1 / 5 executable lines covered'
grep -Fx 'Uncovered: Example.php: 3-6' "$work/output"

fixture branch-hit
expect_result 0 '5 / 5 executable lines covered'
diff -u - "$work/output" <<'EXPECTED'
5 / 5 executable lines covered (100.00000000%).
EXPECTED

# One hit covers the branch. Line 5 is absent from the unit report.
fixture branch-subset
expect_result 0 '4 / 4 executable lines covered'

fixture partial
expect_result 1 '3 / 10 executable lines covered'
diff -u - "$work/output" <<'EXPECTED'
3 / 10 executable lines covered (30.00000000%).
Uncovered: Auth/Token.php: 12-14, 20
Uncovered: Example.php: 2, 5-6
EXPECTED

fixture complete
expect_result 0 '10 / 10 executable lines covered'
diff -u - "$work/output" <<'EXPECTED'
10 / 10 executable lines covered (100.00000000%).
EXPECTED

# Each refusal exits with 2 and prints only its message.
expect_refusal() {
    local expected=$1 status=0
    php scripts/check-line-coverage.php "$work" "$work/src" > "$work/output" 2>&1 || status=$?
    if [[ "$status" -ne 2 ]] || [[ "$(< "$work/output")" != "$expected" ]]; then
        printf 'Expected only "%s" (exit 2), got exit %s.\n' "$expected" "$status" >&2
        cat "$work/output" >&2
        return 1
    fi

    printf 'Coverage refused "%s" (exit 2).\n' "$expected"
}

# Change the HTTP report of route cache mode 0 with a Python statement on "report".
change_http_report() {
    python3 -I - "$work/http-0/http-fixture" "$1" <<'PY'
import json
from pathlib import Path
import sys

path = Path(sys.argv[1])
report = json.loads(path.read_text())
exec(sys.argv[2])
path.write_text(json.dumps(report))
PY
}

fixture union
change_http_report 'report["Other.php"] = report["Example.php"]'
expect_refusal 'Invalid HTTP coverage file entry.'
fixture union
change_http_report 'report["Example.php"] = 1'
expect_refusal 'Invalid HTTP coverage file entry.'
fixture union
change_http_report 'del report["Example.php"]["lines"]'
expect_refusal 'Invalid HTTP coverage file entry.'
fixture union
change_http_report 'report["Example.php"]["lines"] = [0]'
expect_refusal 'Invalid HTTP line number for Example.php.'
fixture union
change_http_report 'report["Example.php"]["lines"] = ["2"]'
expect_refusal 'Invalid HTTP line number for Example.php.'
fixture union
unlink "$work/unit.xml"
expect_refusal 'Missing unit coverage report.'
