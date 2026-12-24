"""Checks that tests/Conformance/bin/run.sh gives a verdict for each scenario
from the report and the exit code of the suite, and fails the control when
they do not agree with the decisions of tests/Conformance/profiles.json.

The script runs in a copy of tests/Conformance/bin with a double of the suite
CLI, a token script and a relay that do not need an instance. The verdict
code comes from the repository.

TMPDIR is the parent of the disposable folder. Each run of run.sh starts a
relay process. The test stops the processes whose command line names the
disposable folder, and checks that they are gone.

Usage: python3 -I tests/Integration/conformance-runner.py
"""

from pathlib import Path
import json
import os
import shutil
import signal
import socket
import subprocess
import tempfile
import time


root = Path(__file__).resolve().parents[2]
profiles = json.loads((root / "tests/Conformance/profiles.json").read_text(encoding="utf-8"))

# The checks that the suite 0.2.0 writes when a scenario cannot run on a
# stateless server, and nothing else (dist/index.js of the pinned release).
SKIP_SIGNALS = {
    "server-session-lifecycle": [{"id": "server-session-lifecycle-skipped", "status": "INFO"}],
    "server-sse-multiple-streams": [{"id": "server-sse-multiple-streams-session", "status": "WARNING"}],
}

PREFIXES = {"server": "server-", "authorization": "authorization-server-"}

DOUBLE = r"""#!/usr/bin/env bash
# Double of the conformance CLI. It gives the listing and, for each scenario,
# the report, the output and the exit code that the test prepared in DOUBLE_REPORTS.
set -euo pipefail
case "$1" in
    --version) echo 0.2.0-double; exit 0 ;;
    list) cat "$DOUBLE_REPORTS/${2#--}.list"; exit 0 ;;
esac
leg=$1
shift
while [ $# -gt 0 ]; do
    case "$1" in
        --scenario) scenario=$2; shift 2 ;;
        -o) out=$2; shift 2 ;;
        *) shift ;;
    esac
done
prefix=server-
[ "$leg" = server ] || prefix=authorization-server-
case_dir="$DOUBLE_REPORTS/$leg/$scenario"
if [ -f "$case_dir.json" ]; then
    mkdir -p "$out/$prefix$scenario-2026-12-24T00-00-00-000Z"
    cp "$case_dir.json" "$out/$prefix$scenario-2026-12-24T00-00-00-000Z/checks.json"
fi
echo "Ran the double for $leg $scenario."
cat "$case_dir.out"
exit "$(cat "$case_dir.code")"
"""

TOKEN = """<?php
file_put_contents($argv[1], 'test-token');
"""

RELAY = """<?php
echo 'ok';
"""


def free_port() -> int:
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


def suite_output(report) -> str:
    """Gives the output of the suite 0.2.0 at the normal end of a run: the summary
    that it prints after it saves the report, just before it exits (dist/index.js)."""
    checks = report if isinstance(report, list) else []
    statuses = [check.get("status") if isinstance(check, dict) else None for check in checks]
    passed, failed, warnings = statuses.count("SUCCESS"), statuses.count("FAILURE"), statuses.count("WARNING")
    return (
        "Results saved to results/scenario\nChecks:\n  [check] STATUS description\n\nTest Results:\n"
        f"Passed: {passed}/{passed + failed}, {failed} failed, {warnings} warnings\n"
    )


def expected_reports(profile: str) -> dict:
    """Gives the report and the exit code of each scenario that conform to profiles.json."""
    reports = {}
    for leg, decisions in profiles[profile].items():
        reports[leg] = {}
        for scenario, entry in decisions["run"].items():
            if entry["expect"] == "skip":
                reports[leg][scenario] = (SKIP_SIGNALS[scenario], 0)
                continue
            ignored = [{"id": check, "status": "FAILURE"} for check in entry.get("ignore", {})]
            reports[leg][scenario] = ([{"id": scenario, "status": "SUCCESS"}, *ignored], 1 if ignored else 0)
    return reports


def processes_of(folder: Path) -> list:
    pids = []
    for proc in Path("/proc").iterdir():
        if not proc.name.isdigit():
            continue
        try:
            cmdline = (proc / "cmdline").read_bytes().replace(b"\0", b" ").decode()
        except OSError:
            continue
        if f"{folder}/" in cmdline:
            pids.append(int(proc.name))
    return pids


def stop_processes_of(folder: Path) -> None:
    for pid in processes_of(folder):
        try:
            os.kill(pid, signal.SIGTERM)
        except ProcessLookupError:
            pass
    for _ in range(50):
        if not processes_of(folder):
            return
        time.sleep(0.1)
    raise SystemExit(f"Processes of {folder} are still running: {processes_of(folder)}")


def run(work: Path, name: str, profile: str, changes: dict, summary: Path | None = None) -> tuple:
    """Runs run.sh for one profile. Changes replace the report, the exit code or the
    output of some scenarios. By default, the output is the normal end for the report."""
    folder = work / name
    tree = folder / "repository"
    bin_folder = tree / "tests/Conformance/bin"
    bin_folder.mkdir(parents=True)
    shutil.copy(root / "tests/Conformance/bin/run.sh", bin_folder)
    shutil.copy(root / "tests/Conformance/bin/verdict.php", bin_folder)
    shutil.copy(root / "tests/Conformance/profiles.json", tree / "tests/Conformance")
    (bin_folder / "token.php").write_text(TOKEN, encoding="utf-8")
    (bin_folder / "relay.php").write_text(RELAY, encoding="utf-8")
    double = tree / "tests/Conformance/node_modules/.bin/conformance"
    double.parent.mkdir(parents=True)
    double.write_text(DOUBLE, encoding="utf-8")
    double.chmod(0o755)
    (tree / "vendor").symlink_to(root / "vendor")

    reports = folder / "reports"
    for leg, scenarios in expected_reports(profile).items():
        (reports / leg).mkdir(parents=True)
        listed = [*profiles[profile][leg]["run"], *profiles[profile][leg]["not_applicable"]]
        (reports / f"{leg}.list").write_text(
            "Scenarios:\n" + "".join(f"  - {scenario} [{profile}]\n" for scenario in listed), encoding="utf-8",
        )
        for scenario, (checks, code) in scenarios.items():
            report, code, output = changes.get((leg, scenario), (checks, code, None))
            (reports / leg / f"{scenario}.out").write_text(suite_output(report) if output is None else output, encoding="utf-8")
            if report is not None:
                text = report if isinstance(report, str) else json.dumps(report)
                (reports / leg / f"{scenario}.json").write_text(text, encoding="utf-8")
            (reports / leg / f"{scenario}.code").write_text(str(code), encoding="utf-8")

    http_root = folder / "http"
    (http_root / "run").mkdir(parents=True)
    fixtures = http_root / "fixtures.json"
    fixtures.write_text(json.dumps({"base_url": "http://127.0.0.1:1"}), encoding="utf-8")
    env = {
        "PATH": os.environ["PATH"],
        "CONFORMANCE_PROFILE": profile,
        "CONFORMANCE_PORT": str(free_port()),
        "HTTP_TEST_ROOT": str(http_root),
        "HTTP_TEST_FIXTURES": str(fixtures),
        "DOUBLE_REPORTS": str(reports),
    }
    if summary is not None:
        env["GITHUB_STEP_SUMMARY"] = str(summary)
    try:
        result = subprocess.run(
            [str(bin_folder / "run.sh")], env=env, capture_output=True, text=True, check=False, timeout=120,
        )
    finally:
        stop_processes_of(folder)
    rows = {}
    for line in result.stdout.splitlines():
        cells = [cell.strip() for cell in line.strip("|").split(" | ")]
        if len(cells) == 5 and cells[0] in PREFIXES:
            rows[(cells[0], cells[1])] = cells[2:]
    return result, rows


def expect_failure(work: Path, name: str, profile: str, leg: str, scenario: str, report, code: int, *details: str,
                   verdict=None, output=None, hidden=None) -> None:
    result, rows = run(work, name, profile, {(leg, scenario): (report, code, output)})
    row = rows.get((leg, scenario))
    if result.returncode == 0 or row is None or row[1] != "FAIL" or not all(detail in row[2] for detail in details) \
            or verdict not in (None, row[0]) or (hidden is not None and hidden in result.stdout + result.stderr):
        raise SystemExit(
            f"{name}: expected a failed control {verdict} for {leg} {scenario} with {details} and a nonzero exit code, "
            f"got exit code {result.returncode} and row {row}.\n{result.stdout}{result.stderr}"
        )
    print(f"{name}: exit code {result.returncode}, | {leg} | {scenario} | {' | '.join(row)} |")


def expect_pass(work: Path, name: str, profile: str, leg: str, scenario: str, report, code: int, verdict: str) -> None:
    result, rows = run(work, name, profile, {(leg, scenario): (report, code, None)})
    row = rows.get((leg, scenario))
    if result.returncode != 0 or row is None or row[:2] != [verdict, "ok"] or any(other[1] != "ok" for other in rows.values()):
        raise SystemExit(
            f"{name}: expected a passed control {verdict} for {leg} {scenario} and exit code 0, "
            f"got exit code {result.returncode} and row {row}.\n{result.stdout}{result.stderr}"
        )
    print(f"{name}: exit code 0, | {leg} | {scenario} | {' | '.join(row)} |")


with tempfile.TemporaryDirectory(prefix="conformance-runner.") as work_name:
    work = Path(work_name)

    for profile in profiles:
        result, rows = run(work, f"valid-{profile}", profile, {})
        legs = profiles[profile]
        expected = {(leg, scenario) for leg in legs for scenario in [*legs[leg]["run"], *legs[leg]["not_applicable"]]}
        if result.returncode != 0 or set(rows) != expected or any(row[1] != "ok" for row in rows.values()):
            raise SystemExit(f"valid-{profile}: expected one passed control for each scenario.\n{result.stdout}{result.stderr}")
        verdicts = {}
        for leg, scenario in rows:
            verdicts.setdefault(rows[(leg, scenario)][0], []).append(scenario)
        print(f"valid-{profile}: exit code 0, " + ", ".join(f"{len(names)} {verdict}" for verdict, names in sorted(verdicts.items())))

    expect_failure(work, "required-scenario-failed", "2025-06-18", "server", "tools-list",
                   [{"id": "fixture-required-check", "status": "FAILURE"}], 1,
                   "Failed checks: fixture-required-check.", verdict="failed")

    summary = work / "public-summary"
    result, _ = run(work, "public-failure", "2025-06-18", {
        ("server", "tools-list"): ([{"id": "private-fixture-check-id", "status": "FAILURE"}], 1, None),
    }, summary=summary)
    public = summary.read_text(encoding="utf-8")
    if result.returncode != 1 or "| server | tools-list | failed | FAIL |" not in public:
        raise SystemExit("Expected the public summary to retain the failed scenario verdict.")
    if "private-fixture-check-id" in public:
        raise SystemExit("The public summary exposes raw check identifiers.")

    success = [{"id": "tools-list", "status": "SUCCESS"}, {"id": "wire-schema-valid", "status": "SUCCESS"}]
    expect_failure(work, "killed-after-report", "2025-06-18", "server", "tools-list", success, 137, "137")
    expect_failure(work, "error-after-report", "2025-06-18", "server", "tools-list", success, 1, "exit code 1")
    expect_failure(work, "usage-error-after-report", "2026-07-28", "authorization", "authorization-server-metadata-endpoint",
                   [{"id": "authorization-server-metadata", "status": "SUCCESS"}], 2, "exit code 2")
    ignored = [{"id": "sep-2575-server-implements-discover", "status": "SUCCESS"}] + [
        {"id": check, "status": "FAILURE"} for check in profiles["2026-07-28"]["server"]["run"]["server-stateless"]["ignore"]
    ]
    expect_failure(work, "ignored-failures-without-exit-code-1", "2026-07-28", "server", "server-stateless", ignored, 0, "exit code 0")
    # The same report and the same exit code 1 pass only at the normal end of the suite.
    expect_pass(work, "normal-end-with-ignored-failures", "2026-07-28", "server", "server-stateless", ignored, 1, "passed")
    expect_failure(work, "cli-error-with-ignored-failures", "2026-07-28", "server", "server-stateless", ignored, 1,
                   "exit code 1", "The suite reported an error of its command line.", verdict="failed",
                   output="Results saved to results/server-stateless\nServer test error: Error: private diagnostic\n",
                   hidden="private diagnostic")
    expect_failure(work, "no-normal-end-with-ignored-failures", "2026-07-28", "server", "server-stateless", ignored, 1,
                   "exit code 1", "The suite output has no proof of a normal end.", verdict="failed",
                   output="Results saved to results/server-stateless\n")
    expect_failure(work, "authorization-cli-error-after-report", "2026-07-28", "authorization", "authorization-server-metadata-endpoint",
                   [{"id": "authorization-server-metadata", "status": "SUCCESS"}], 0,
                   "exit code 0", "The suite reported an error of its command line.", verdict="failed",
                   output="Authorization server test error: Error: private diagnostic\n", hidden="private diagnostic")
    expect_failure(work, "killed-without-report", "2025-11-25", "server", "ping", None, 137, "137")

    expect_failure(work, "empty-check", "2025-06-18", "server", "server-session-lifecycle", [{}], 0,
                   "exit code 0", "Check 1 of the report has no id.", verdict="invalid report")
    expect_failure(work, "unknown-status", "2025-11-25", "server", "server-sse-multiple-streams",
                   [{"id": "server-sse-multiple-streams-session", "status": "PENDING"}], 0,
                   "Check 1 of the report has no known status.", verdict="invalid report")
    expect_failure(work, "no-json", "2025-06-18", "server", "tools-list", "not json", 0,
                   "The report is not a JSON list of checks.", verdict="invalid report")
    expect_failure(work, "check-instead-of-list", "2026-07-28", "server", "tools-list", {"id": "tools-list", "status": "SUCCESS"}, 0,
                   "The report is not a JSON list of checks.", verdict="invalid report")
    expect_failure(work, "object-with-number-keys", "2025-06-18", "server", "tools-list",
                   {"0": {"id": "tools-list", "status": "SUCCESS"}}, 0,
                   "The report is not a JSON list of checks.", verdict="invalid report")
    expect_pass(work, "list-instead-of-object-with-number-keys", "2025-06-18", "server", "tools-list",
                [{"id": "tools-list", "status": "SUCCESS"}], 0, "passed")
    expect_failure(work, "no-skip-signal", "2025-06-18", "server", "server-session-lifecycle",
                   [{"id": "server-session-lifecycle-note", "status": "INFO"}], 0, "no skip signal", verdict="inconclusive")

    leftovers = [path for path in work.iterdir() if processes_of(path)]
    if leftovers:
        raise SystemExit(f"Processes are still running for {leftovers}.")

print("MCP conformance runner verdicts, exit codes and cleanup passed.")
