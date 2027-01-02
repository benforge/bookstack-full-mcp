from pathlib import Path
import json
import os
import re
import subprocess
import tempfile

import yaml


root = Path(__file__).resolve().parents[2]
workflow_path = root / ".github/workflows/conformance.yml"
if not workflow_path.is_file():
    raise SystemExit("Missing MCP conformance workflow for profiles 2026-07-28, 2025-11-25 and 2025-06-18.")

source = workflow_path.read_text(encoding="utf-8")
workflow = yaml.load(source, Loader=yaml.BaseLoader)
# tests/Integration/ci-triggers.py checks the events that run the workflow.
if "github.ref == 'refs/heads/main'" not in source:
    raise SystemExit("Expected the latest suite to run on main only.")

job = workflow["jobs"]["conformance"]
if workflow.get("permissions") is not None or job["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected a conformance job with a read-only token.")
if re.search(r"\bsecrets\s*[.\[]", source) or source.count("upload-artifact") != 1:
    raise SystemExit("Expected a conformance job without secrets and with one profile artifact.")
if job["runs-on"] != "ubuntu-24.04" or not job["services"].get("mysql"):
    raise SystemExit("Expected a fresh MySQL service on a GitHub-hosted runner.")

profiles = list(json.loads((root / "tests/Conformance/profiles.json").read_text(encoding="utf-8")))
strategy = job["strategy"]
if strategy["matrix"]["profile"] != profiles or strategy["fail-fast"] != "false":
    raise SystemExit(f"Expected one independent job for each profile of profiles.json: {profiles}.")
if "${{ matrix.profile }}" not in job["name"]:
    raise SystemExit("Expected the profile in the name of each job.")

steps = job["steps"]
uploads = [step["with"]["path"] for step in steps if "upload-artifact" in step.get("uses", "")]
if uploads != ["${{ runner.temp }}/measurement.json"]:
    raise SystemExit("Expected only the profile verdict.")

for step in steps:
    if "uses" in step and not re.fullmatch(r"[^@]+@[0-9a-f]{40}", step["uses"]):
        raise SystemExit(f"Expected a full action SHA in {step['uses']}.")
    if "continue-on-error" in step or "${{" in step.get("run", ""):
        raise SystemExit(f"Expected each step to fail the job, with expressions in env only: {step.get('name')}")
if "continue-on-error" in job:
    raise SystemExit("Expected a failed step to fail the job.")

checkout = steps[0]
if not checkout.get("uses", "").startswith("actions/checkout@") or checkout["with"].get("persist-credentials") != "false":
    raise SystemExit("Expected a first checkout step that does not keep the token.")
repository = checkout["with"].get("path", ".")

composer_workflow = yaml.load((root / ".github/workflows/composer.yml").read_text(encoding="utf-8"), Loader=yaml.BaseLoader)
expected_composer = next(
    step["with"]["tools"] for step in composer_workflow["jobs"]["check"]["steps"]
    if step.get("uses", "").startswith("shivammathur/setup-php@")
)
php_setups = [step for step in steps if step.get("uses", "").startswith("shivammathur/setup-php@")]
if [step["with"]["php-version"] for step in php_setups] != ["8.5"] or php_setups[0]["with"].get("tools") != expected_composer:
    raise SystemExit(f"Expected one PHP 8.5 setup with {expected_composer} for the tools and the instance.")

node_setups = [step for step in steps if step.get("uses", "").startswith("actions/setup-node@")]
if len(node_setups) != 1 or not re.fullmatch(r"\d+\.\d+\.\d+", node_setups[0]["with"].get("node-version", "")):
    raise SystemExit("Expected one setup-node step with an exact Node.js version.")
if node_setups[0]["with"].get("package-manager-cache") != "false":
    raise SystemExit("Expected setup-node without a dependency cache.")

scripts = [step["run"] for step in steps if "run" in step]
for script in scripts:
    subprocess.run(["bash", "-n"], input=script, text=True, check=True)
commands = "\n".join(scripts)

npm_steps = [step for step in steps
             if step.get("if") == "env.SUITE_TRACK == 'pinned' && env.CACHE_ONLY != 'true'" and "npm ci" in step.get("run", "")]
if len(npm_steps) != 1 or "--ignore-scripts" not in npm_steps[0]["run"]:
    raise SystemExit("Expected one npm ci step without install scripts, from the lock file.")
if npm_steps[0].get("working-directory") != f"{repository}/tests/Conformance":
    raise SystemExit("Expected npm ci in tests/Conformance, where the lock file is.")
latest_jobs = [job for job in workflow["jobs"].values() if set(job.get("outputs", {})) == {"version", "sha"}]
if len(latest_jobs) != 1 or latest_jobs[0]["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected one read-only job to select the same release and SHA for all profiles.")
if not any("@modelcontextprotocol/conformance@latest" in step.get("run", "") for step in latest_jobs[0]["steps"]):
    raise SystemExit("Expected the release selection to query the official suite.")
if "latest" not in job.get("needs", []) or not any("needs.latest.outputs.version" in str(step.get("env", {})) for step in steps):
    raise SystemExit("Expected the profiles to use the selected version.")
if not any(step.get("if") == "${{ always() && env.CACHE_ONLY != 'true' }}" and "job.status" in str(step.get("env", {})) for step in steps):
    raise SystemExit("Expected a summary with the status of each profile, also after a failure.")

for command in ("composer install --no-dev", "composer check-platform-reqs --no-dev", "git diff --exit-code -- composer.lock"):
    if command not in commands:
        raise SystemExit(f"Missing BookStack host check: {command}")
if "ignore-platform" in commands:
    raise SystemExit("Expected the real BookStack platform check.")

runner = "tests/Http/bin/run-installed.sh"
suite = "tests/Conformance/bin/run.sh"
conformance_steps = [step for step in steps if runner in step.get("run", "")]
if len(conformance_steps) != 1 or not re.search(rf"{re.escape(runner)} [01] -- {re.escape(suite)}(?:\s|$)", conformance_steps[0]["run"] + "\n"):
    raise SystemExit(f"Expected one step that runs {suite} on the installed module.")
step = conformance_steps[0]
env = step.get("env", {})
if step.get("if") != "env.CACHE_ONLY != 'true'" or step.get("working-directory") != repository:
    raise SystemExit("Expected the conformance step to run from the repository after each earlier step.")
if env.get("CONFORMANCE_PROFILE") != "${{ matrix.profile }}" or env.get("HTTP_TEST_WORK") != "${{ runner.temp }}":
    raise SystemExit("Expected the profile of the job and the work folder in the runner temp folder.")
if not env.get("HTTP_TEST_BOOKSTACK"):
    raise SystemExit("Expected the folder of the BookStack host.")

lock_steps = steps[steps.index(step) + 1:]
if not any("git diff --exit-code -- composer.lock" in later.get("run", "") for later in lock_steps):
    raise SystemExit("Expected a check of the host lock file after the conformance run.")


def run_step(status: int) -> subprocess.CompletedProcess:
    """Runs the script of the step as GitHub runs a bash step, with a stub runner."""
    with tempfile.TemporaryDirectory() as work:
        folder = Path(work, step["working-directory"])
        stub = folder / runner
        stub.parent.mkdir(parents=True)
        stub.write_text(
            '#!/usr/bin/env bash\necho "stub $* profile=$CONFORMANCE_PROFILE"\nexit "$STUB_STATUS"\n',
            encoding="utf-8",
        )
        stub.chmod(0o755)
        script = Path(work, "step.sh")
        script.write_text(step["run"], encoding="utf-8")
        values = {name: "fixture" for name in env}
        values.update(PATH=os.environ["PATH"], RUNNER_TEMP=work, STUB_STATUS=str(status), CONFORMANCE_PROFILE="2025-06-18")
        result = subprocess.run(
            ["bash", "--noprofile", "--norc", "-eo", "pipefail", str(script)],
            cwd=folder, env=values, capture_output=True, text=True, check=False,
        )
        log = Path(work, "conformance.log").read_text(encoding="utf-8")
        return result, log


if run_step(1)[0].returncode == 0:
    raise SystemExit("A failed conformance run must fail the step.")
passed, log = run_step(0)
if passed.returncode != 0 or f"-- {suite} profile=2025-06-18" not in log or passed.stdout:
    raise SystemExit(f"Expected the step to pass and run the suite for the profile: {passed.stdout}{passed.stderr}")

# The source commit of the reviewed pin, docs/conformance.md. A Dependabot pull request changes
# the pin only, so a new version must not show this commit as its source.
reviewed_version, reviewed_sha = "0.2.0", "42652fa94e5797dab97380c765564ecb2d4ccbbe"
summary_step = next(step for step in steps if step.get("name") == "Record suite identity and profile status")


def pinned_summary(version: str) -> str:
    """Runs the summary step of a pinned job with the installed version, and returns its summary."""
    with tempfile.TemporaryDirectory() as work:
        summary = Path(work, "summary.md")
        values = {name: value for name, value in summary_step.get("env", {}).items() if "${{" not in value}
        values.update(
            PATH=os.environ["PATH"], GITHUB_STEP_SUMMARY=str(summary), SUITE_TRACK="pinned",
            PINNED_VERSION=version, PROFILE="2025-06-18", PROFILE_STATUS="success",
        )
        subprocess.run(
            ["bash", "--noprofile", "--norc", "-eo", "pipefail", "-c", summary_step["run"]],
            cwd=work, env=values, check=True,
        )
        return summary.read_text(encoding="utf-8")


reviewed = pinned_summary(reviewed_version)
if f"Suite: {reviewed_version} (pinned), source SHA: {reviewed_sha}." not in reviewed:
    raise SystemExit(f"Expected the reviewed source commit for the reviewed pin: {reviewed}")
other = pinned_summary("0.1.16")
if re.search(r"\b[0-9a-f]{7,40}\b", other) or "Suite: 0.1.16 (pinned), source SHA: to verify" not in other:
    raise SystemExit(f"Expected no source commit and a source to verify for a version that is not the reviewed one: {other}")

print("MCP conformance workflow, profiles, pins and permissions passed.")
