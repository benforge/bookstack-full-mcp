from pathlib import Path
import os
import re
import subprocess
import tempfile

import yaml


workflow_path = Path(__file__).resolve().parents[2] / ".github/workflows/bookstack.yml"
if not workflow_path.is_file():
    raise SystemExit("Missing BookStack host workflow for PHP 8.3, 8.4 and 8.5.")

source = workflow_path.read_text(encoding="utf-8")
workflow = yaml.load(source, Loader=yaml.BaseLoader)
if workflow["on"] != {"pull_request": "", "push": {"branches": ["main"]}}:
    raise SystemExit("Expected all pull requests and pushes to main only.")

job = workflow["jobs"]["host"]
if workflow.get("permissions") is not None or job["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected a host job with a read-only token.")
if re.search(r"\bsecrets\s*[.\[]", source):
    raise SystemExit("Expected a host job without secrets.")

strategy = job["strategy"]
if strategy["matrix"]["php"] != ["8.3", "8.4", "8.5"] or strategy["fail-fast"] != "false":
    raise SystemExit("Expected an independent verdict for each supported PHP version.")

if not job["services"].get("mysql") or job["runs-on"] != "ubuntu-24.04":
    raise SystemExit("Expected a fresh MySQL service on a GitHub-hosted runner.")

steps = job["steps"]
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

php_setups = [step for step in steps if step.get("uses", "").startswith("shivammathur/setup-php@")]
php_setup = php_setups[-1]
if php_setup["with"]["php-version"] != "${{ matrix.php }}":
    raise SystemExit("Expected the last setup-php step to make each matrix version the default PHP.")
if len(php_setups) != 2 or php_setups[0]["with"]["php-version"] != "8.5":
    raise SystemExit("Expected a PHP 8.5 setup for the development tools before the matrix version.")

composer_workflow_path = workflow_path.with_name("composer.yml")
composer_workflow = yaml.load(composer_workflow_path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)
composer_setup = next(
    step for step in composer_workflow["jobs"]["check"]["steps"]
    if step.get("uses", "").startswith("shivammathur/setup-php@")
)
expected_composer = composer_setup["with"]["tools"]
bookstack_composer = php_setup["with"].get("tools", "")
if not re.fullmatch(r"composer:\d+\.\d+\.\d+", expected_composer) or bookstack_composer != expected_composer:
    raise SystemExit(f"Expected {expected_composer} from composer.yml, got {bookstack_composer} in bookstack.yml.")

scripts = [step["run"] for step in steps if "run" in step]
for script in scripts:
    subprocess.run(["bash", "-n"], input=script, text=True, check=True)

commands = "\n".join(scripts)
for command in (
    "composer install --no-dev",
    "composer check-platform-reqs --no-dev",
    "php artisan migrate --force",
    "php artisan serve",
    "/status",
):
    if command not in commands:
        raise SystemExit(f"Missing BookStack host check: {command}")

if "ignore-platform" in commands or "composer check\n" in commands:
    raise SystemExit("Expected the real BookStack platform check and a separate Composer harness.")

runner = "tests/Http/bin/run-installed.sh"
http_steps = [step for step in steps if runner in step.get("run", "")]
modes = [re.search(rf"{re.escape(runner)} ([01])\n", step["run"] + "\n") for step in http_steps]
if [mode and mode.group(1) for mode in modes] != ["0", "1"]:
    raise SystemExit("Expected one step for the HTTP checks without the route cache, then one with it.")

for step in http_steps:
    env = step.get("env", {})
    if "if" in step or step.get("working-directory") != repository or env.get("HTTP_TEST_PEST_PHP") != "php8.5":
        raise SystemExit(f"Expected Pest on PHP 8.5 from the repository, in each run: {step.get('name')}")
    if env.get("HTTP_TEST_WORK") != "${{ runner.temp }}" or not env.get("HTTP_TEST_BOOKSTACK"):
        raise SystemExit(f"Expected the work folders in the runner temp folder: {step.get('name')}")

lock_steps = steps[steps.index(http_steps[-1]) + 1:]
if not any("git diff --exit-code -- composer.lock" in step.get("run", "") for step in lock_steps):
    raise SystemExit("Expected a check of the host lock file after the HTTP checks.")


def run_step(step: dict, status: int) -> subprocess.CompletedProcess:
    """Runs the script of a step as GitHub runs a bash step, with a stub runner."""
    with tempfile.TemporaryDirectory() as work:
        folder = Path(work, step["working-directory"])
        stub = folder / runner
        stub.parent.mkdir(parents=True)
        stub.write_text('#!/usr/bin/env bash\necho "stub route_cache=$1"\nexit "$STUB_STATUS"\n', encoding="utf-8")
        stub.chmod(0o755)
        script = Path(work, "step.sh")
        script.write_text(step["run"], encoding="utf-8")
        env = {name: "fixture" for name in step.get("env", {})}
        env.update(PATH=os.environ["PATH"], STUB_STATUS=str(status))
        return subprocess.run(
            ["bash", "--noprofile", "--norc", "-eo", "pipefail", str(script)],
            cwd=folder, env=env, capture_output=True, text=True, check=False,
        )


for step, mode in zip(http_steps, ["0", "1"]):
    if run_step(step, 1).returncode == 0:
        raise SystemExit(f"A failed HTTP run must fail the step: {step['name']}")
    passed = run_step(step, 0)
    if passed.returncode != 0 or f"stub route_cache={mode}" not in passed.stdout:
        raise SystemExit(f"Expected the step to pass and show route_cache={mode}: {step['name']}")

print("BookStack host matrix, permissions, startup and installed module checks passed.")
