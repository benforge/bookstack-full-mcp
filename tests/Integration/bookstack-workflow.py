from pathlib import Path
import json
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
# tests/Integration/ci-triggers.py checks the events that run the workflow.

job = workflow["jobs"]["host"]
if workflow.get("permissions") is not None or job["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected a host job with a read-only token.")
if re.search(r"\bsecrets\s*[.\[]", source):
    raise SystemExit("Expected a host job without secrets.")

strategy = job["strategy"]
if strategy["matrix"]["php"] != ["8.3", "8.4", "8.5"] or strategy["fail-fast"] != "false":
    raise SystemExit("Expected an independent verdict for each supported PHP version.")

if strategy["matrix"]["resolution"] != ["locked", "latest"]:
    raise SystemExit("Expected locked and latest jobs for each host PHP version.")

if not job["services"].get("mysql") or job["runs-on"] != "ubuntu-24.04":
    raise SystemExit("Expected a fresh MySQL service on a GitHub-hosted runner.")

# The repository is public, so the artifacts and caches of its runs are public
# too. No workflow keeps or moves files that way: the release ZIP stays on the
# runner of the job that builds and tests it.
for path in sorted(workflow_path.parent.glob("*.yml")):
    for name, checked in yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)["jobs"].items():
        for step in checked["steps"]:
            action = step.get("uses", "").split("@")[0]
            if action in ("actions/upload-artifact", "actions/download-artifact", "actions/cache") \
                    or "cache" in step.get("with", {}):
                raise SystemExit(
                    f"Expected no artifact or cache in {path.name}, so the release ZIP stays on the runner: "
                    f"{step.get('name', action)}"
                )
        if "outputs" in checked and (path.name != "conformance.yml" or set(checked["outputs"]) != {"version", "sha"}):
            raise SystemExit(f"Unexpected job outputs in {path.name}: {name}")

if set(workflow["jobs"]) != {"host"}:
    raise SystemExit("Expected only the host matrix. Each host job builds and tests its own release ZIP.")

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
host_resolutions = [step for step in steps if "scripts/ci-composer.sh host" in step.get("run", "")]
if len(host_resolutions) != 1 or host_resolutions[0]["env"]["COMPOSER_RESOLUTION"] != "${{ matrix.resolution }}":
    raise SystemExit("Expected the host resolver to use the matrix mode.")
if 'cmp composer.lock ../bookstack-source/composer.lock' not in host_resolutions[0]["run"]:
    raise SystemExit("Expected the locked job to check the upstream lock after installation.")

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
    "scripts/ci-composer.sh host",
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

# Each host job builds the release ZIP of its commit with the PHP version of
# the matrix, checks its SHA-256, then installs these bytes.
builds = [step for step in steps if "php scripts/build-release.php" in step.get("run", "")]
if len(builds) != 1 or builds[0].get("working-directory") != repository or not builds[0].get("id"):
    raise SystemExit("Expected one release build step from the repository in the host job, with an id for its outputs.")
build = builds[0]
host_install = next(step for step in steps if "scripts/ci-composer.sh host" in step.get("run", ""))
audit_command = "composer audit --locked --no-dev --no-interaction"
host_audits = [step for step in steps if audit_command in step.get("run", "")]
if len(host_audits) != 1:
    raise SystemExit("Expected one blocking audit of the host production lock in each latest job.")
host_audit = host_audits[0]
if (host_audit["run"].strip() != audit_command
        or host_audit.get("if") != "matrix.resolution == 'latest'"
        or host_audit.get("working-directory") != host_install.get("working-directory")
        or not steps.index(host_install) < steps.index(host_audit) < steps.index(build)):
    raise SystemExit("Expected the host audit in latest jobs only, after host install and before the release build.")
if not steps.index(php_setup) < steps.index(host_install) < steps.index(build) < steps.index(http_steps[0]):
    raise SystemExit("Expected the release build on the matrix PHP, after the host install and before the HTTP checks.")
if "sha256sum -c SHA256SUMS" not in build["run"]:
    raise SystemExit("Expected a check of the SHA-256 of the release ZIP after its build.")
if build["env"].get("COMPOSER_RESOLUTION") != "${{ matrix.resolution }}":
    raise SystemExit("Expected the module resolver to use the host job mode.")
release_folder = build.get("env", {}).get("RELEASE_OUTPUT", "")
if not release_folder.startswith("${{ runner.temp }}/") or build["env"].get("RELEASE_HOST") != "${{ github.workspace }}/bookstack":
    raise SystemExit("Expected the release ZIP of the host of the job, in the runner temp folder.")
zip_output = f"${{{{ steps.{build['id']}.outputs.zip }}}}"
sha256_output = f"${{{{ steps.{build['id']}.outputs.sha256 }}}}"

for step in http_steps + data_loss_steps:
    env = step.get("env", {})
    if "if" in step or step.get("working-directory") != repository or env.get("HTTP_TEST_PEST_PHP") != "php8.5":
        raise SystemExit(f"Expected Pest on PHP 8.5 from the repository, in each run: {step.get('name')}")
    if env.get("HTTP_TEST_WORK") != "${{ runner.temp }}" or not env.get("HTTP_TEST_BOOKSTACK"):
        raise SystemExit(f"Expected the work folders in the runner temp folder: {step.get('name')}")
    if env.get("HTTP_TEST_MODULE_ZIP") != f"{release_folder}/{zip_output}" \
            or env.get("HTTP_TEST_MODULE_ZIP_SHA256") != sha256_output:
        raise SystemExit(f"Expected the install of the release ZIP of the job and its SHA-256: {step.get('name')}")

lock_steps = steps[steps.index(data_loss_steps[0]) + 1:]
if not any('cmp bookstack/composer.lock "$RUNNER_TEMP/host-installed.lock"' in step.get("run", "") for step in lock_steps):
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

# A build-release.php that writes a fixture ZIP, as the real script writes its files.
FAKE_BUILD = """<?php
[, , $output] = $argv;
mkdir($output, 0755, true);
$zip = 'bookstack-full-mcp-v0.0.0-fixture.zip';
file_put_contents("$output/$zip", "FIXTURE-ZIP-BYTES\\n");
$sha256 = hash_file('sha256', "$output/$zip");
$sums = getenv('STUB_TAMPER') === '1' ? str_repeat('0', 64) : $sha256;
file_put_contents("$output/SHA256SUMS", "$sums  $zip\\n");
$json = json_encode(['git_sha' => 'fixture', 'zip' => $zip, 'zip_sha256' => $sha256], JSON_PRETTY_PRINT) . "\\n";
file_put_contents("$output/release.json", $json);
echo $json;
"""


def run_build(step: dict, tamper: bool) -> tuple[subprocess.CompletedProcess, str, str, dict]:
    """Runs the build step with a fake build-release.php. Gives the result, the step outputs and the summary."""
    with tempfile.TemporaryDirectory() as work:
        folder = Path(work, step["working-directory"])
        (folder / "scripts").mkdir(parents=True)
        (folder / "scripts/build-release.php").write_text(FAKE_BUILD, encoding="utf-8")
        script = Path(work, "step.sh")
        script.write_text(step["run"], encoding="utf-8")
        env = {
            "PATH": os.environ["PATH"],
            "COMPOSER_RESOLUTION": "latest",
            "RELEASE_HOST": str(Path(work, "bookstack")),
            "RELEASE_OUTPUT": str(Path(work, "release")),
            "GITHUB_OUTPUT": str(Path(work, "output")),
            "GITHUB_STEP_SUMMARY": str(Path(work, "summary")),
            "STUB_TAMPER": "1" if tamper else "0",
        }
        result = subprocess.run(
            ["bash", "--noprofile", "--norc", "-eo", "pipefail", str(script)],
            cwd=folder, env=env, capture_output=True, text=True, check=False,
        )
        read = lambda name: Path(work, name).read_text(encoding="utf-8") if Path(work, name).is_file() else ""
        release = json.loads(read("release/release.json") or "{}")
        return result, read("output"), read("summary"), release


if run_build(build, True)[0].returncode == 0:
    raise SystemExit("A release ZIP that does not match SHA256SUMS must fail the build step.")
built, step_outputs, summary, fixture = run_build(build, False)
if built.returncode != 0:
    raise SystemExit(f"Expected the build step to pass: {built.stderr}")
if sorted(step_outputs.splitlines()) != sorted([f"sha256={fixture['zip_sha256']}", f"zip={fixture['zip']}"]):
    raise SystemExit(f"Expected only the ZIP name and SHA-256 in the step outputs: {step_outputs}")
if fixture["zip_sha256"] not in summary:
    raise SystemExit("Expected the evidence of the release ZIP in the run summary.")
if "FIXTURE-ZIP-BYTES" in built.stdout + built.stderr + step_outputs + summary:
    raise SystemExit("Expected the bytes of the release ZIP out of the log, the step outputs and the summary.")

print("Release ZIP build in each host job, BookStack host matrix, permissions, startup and installed module checks passed.")
