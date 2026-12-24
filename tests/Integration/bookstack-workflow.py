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

if set(workflow["jobs"]) != {"release", "host"}:
    raise SystemExit("Expected a release ZIP job and the host matrix.")

for checked in workflow["jobs"].values():
    for step in checked["steps"]:
        if "uses" in step and not re.fullmatch(r"[^@]+@[0-9a-f]{40}", step["uses"]):
            raise SystemExit(f"Expected a full action SHA in {step['uses']}.")
        if "continue-on-error" in step or "${{" in step.get("run", ""):
            raise SystemExit(f"Expected each step to fail the job, with expressions in env only: {step.get('name')}")
        if "run" in step:
            subprocess.run(["bash", "-n"], input=step["run"], text=True, check=True)
    if "continue-on-error" in checked:
        raise SystemExit("Expected a failed step to fail the job.")

steps = job["steps"]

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
data_loss = f"{runner} 0 -- tests/Http/bin/data-loss-mutation.sh"
http_steps = [step for step in steps if re.fullmatch(rf"{re.escape(runner)} [01]\n?", step.get("run", ""))]
modes = [step["run"].strip()[-1] for step in http_steps]
if modes != ["0", "1"]:
    raise SystemExit("Expected one step for the HTTP checks without the route cache, then one with it.")
data_loss_steps = [step for step in steps if step.get("run", "").strip() == data_loss]
if len(data_loss_steps) != 1 or steps.index(data_loss_steps[0]) < steps.index(http_steps[-1]):
    raise SystemExit("Expected the check of the replacement with lost module data after the HTTP checks.")

# The release job builds the ZIP once. Each host job installs this exact ZIP.
release = workflow["jobs"]["release"]
if release["permissions"] != {"contents": "read"} or release["runs-on"] != "ubuntu-24.04" or "services" in release:
    raise SystemExit("Expected a release job with a read-only token and no service.")
release_steps = release["steps"]
release_checkout = release_steps[0]
if not release_checkout.get("uses", "").startswith("actions/checkout@") \
        or release_checkout["with"].get("persist-credentials") != "false" \
        or release_checkout["with"].get("path", ".") != repository:
    raise SystemExit("Expected a first checkout step in the release job that does not keep the token.")
release_php = [step for step in release_steps if step.get("uses", "").startswith("shivammathur/setup-php@")]
if len(release_php) != 1 or release_php[0]["with"]["php-version"] != "8.3" \
        or release_php[0]["with"].get("tools") != expected_composer:
    raise SystemExit(f"Expected the release ZIP built on PHP 8.3, the lowest supported version, with {expected_composer}.")
release_commands = "\n".join(step["run"] for step in release_steps if "run" in step)
for command in ("e3198608d9f6c797ab31fec8b3fa38821ed45f33", "composer install --no-dev", "git diff --exit-code -- composer.lock"):
    if command not in release_commands:
        raise SystemExit(f"Missing release host step: {command}")
builds = [step for step in release_steps if "php scripts/build-release.php" in step.get("run", "")]
if len(builds) != 1 or builds[0].get("working-directory") != repository or not builds[0].get("id"):
    raise SystemExit("Expected one release build step from the repository, with an id for its outputs.")
build = builds[0]
release_folder = build.get("env", {}).get("RELEASE_OUTPUT")
if not release_folder or not release_folder.startswith("${{ runner.temp }}/"):
    raise SystemExit("Expected the release ZIP in the runner temp folder.")
outputs = {name: f"${{{{ steps.{build['id']}.outputs.{name} }}}}" for name in ("artifact", "zip", "sha256")}
if release.get("outputs") != outputs:
    raise SystemExit(f"Expected the job outputs {outputs}.")
uploads = [step for step in release_steps if step.get("uses", "").startswith("actions/upload-artifact@")]
if len(uploads) != 1 or release_steps.index(uploads[0]) < release_steps.index(build):
    raise SystemExit("Expected one upload of the release ZIP after its build.")
upload = uploads[0]["with"]
if upload != {"name": outputs["artifact"], "path": release_folder + "/", "if-no-files-found": "error", "retention-days": "90"}:
    raise SystemExit(f"Expected the upload of the release folder as the artifact of the build, kept 90 days: {upload}")

if job.get("needs") != "release":
    raise SystemExit("Expected the host jobs after the release job.")
downloads = [step for step in steps if step.get("uses", "").startswith("actions/download-artifact@")]
if len(downloads) != 1 or steps.index(downloads[0]) > steps.index(http_steps[0]):
    raise SystemExit("Expected one download of the release ZIP before the HTTP checks.")
download = downloads[0]["with"]
if download != {"name": "${{ needs.release.outputs.artifact }}", "path": "${{ runner.temp }}/release"}:
    raise SystemExit(f"Expected the download of the release artifact of this run: {download}")

for step in http_steps + data_loss_steps:
    env = step.get("env", {})
    if "if" in step or step.get("working-directory") != repository or env.get("HTTP_TEST_PEST_PHP") != "php8.5":
        raise SystemExit(f"Expected Pest on PHP 8.5 from the repository, in each run: {step.get('name')}")
    if env.get("HTTP_TEST_WORK") != "${{ runner.temp }}" or not env.get("HTTP_TEST_BOOKSTACK"):
        raise SystemExit(f"Expected the work folders in the runner temp folder: {step.get('name')}")
    if env.get("HTTP_TEST_MODULE_ZIP") != "${{ runner.temp }}/release/${{ needs.release.outputs.zip }}" \
            or env.get("HTTP_TEST_MODULE_ZIP_SHA256") != "${{ needs.release.outputs.sha256 }}":
        raise SystemExit(f"Expected the install of the release ZIP and its SHA-256: {step.get('name')}")

lock_steps = steps[steps.index(data_loss_steps[0]) + 1:]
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

print("Release ZIP job, BookStack host matrix, permissions, startup and installed module checks passed.")
