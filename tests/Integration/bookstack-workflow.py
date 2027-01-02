from pathlib import Path
import json
import os
import re
import runpy
import subprocess
import tempfile

import yaml


ROOT = Path(__file__).resolve().parents[2]
workflow_path = ROOT / ".github/workflows/bookstack.yml"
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

matrix_values = runpy.run_path(str(Path(__file__).with_name("ci-triggers.py")))["matrix_values"]
for event in ("push", "pull_request", "schedule", "workflow_dispatch"):
    resolutions = ["locked"] if event in ("push", "pull_request") else ["locked", "latest"]
    expected = [{"php": php, "resolution": mode} for php in strategy["matrix"]["php"] for mode in resolutions]
    actual = matrix_values(job, {"github.event_name": event})
    if actual != expected:
        raise SystemExit(f"Expected {resolutions} for each host PHP version on {event}, got {actual}.")

if not job["services"].get("mysql") or job["runs-on"] != "ubuntu-24.04":
    raise SystemExit("Expected a fresh MySQL service on a GitHub-hosted runner.")

# The release ZIP stays on the runner of the job that builds and tests it.
# tests/Integration/composer-cache.py limits the artifacts and each cache except
# the Composer cache of package archives. The only job outputs are the suite
# release, the mutation batch names, the list of stable BookStack tags and
# the lookup result for previous runs. Badge publication requires the exact main ref.
allowed_outputs = {
    ("badges.yml", "calculate"): {"main"},
    ("conformance.yml", "latest"): {"version", "sha"},
    ("composer.yml", "batches"): {"batches"},
    ("bookstack-watch.yml", "discover"): {"tags"},
}
for path in sorted(workflow_path.parent.glob("*.yml")):
    for name, checked in yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)["jobs"].items():
        expected = {"reuse"} if name == "previous" else allowed_outputs.get((path.name, name))
        if "outputs" in checked and set(checked["outputs"]) != expected:
            raise SystemExit(f"Unexpected job outputs in {path.name}: {name}")

if set(workflow["jobs"]) != {"host", "previous"}:
    raise SystemExit("Expected the lookup job and one host matrix that builds and tests the release ZIP.")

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
parallel = 'scripts/run-parallel.sh "$reports" "$HTTP_TEST_PEST_PHP" "$HTTP_TEST_PROCESSES"'
http_steps = [step for step in steps if parallel in step.get("run", "")]
if len(http_steps) != 1 or any(re.search(rf"{re.escape(runner)} [01]\s*$", step.get("run", ""), re.M) for step in steps):
    raise SystemExit("Expected one step that runs the HTTP checks with and without the route cache at the same time.")
data_loss_steps = [step for step in steps if step.get("run", "").strip() == data_loss]
if len(data_loss_steps) != 1 or steps.index(data_loss_steps[0]) < steps.index(http_steps[-1]):
    raise SystemExit("Expected the check of the replacement with lost module data after the HTTP checks.")
if http_steps[0]["env"].get("HTTP_TEST_PROCESSES") != "2":
    raise SystemExit("Expected 2 Pest workers for each HTTP mode, so that the two modes use the 4 CPUs of the runner.")
# Each HTTP worker creates its own database, as in the Composer job.
grants = [step for step in steps if "GRANT ALL ON `bsfm\\_%`.* TO 'bookstack_ci'@'%';" in step.get("run", "")]
if len(grants) != 1 or steps.index(grants[0]) > steps.index(http_steps[0]):
    raise SystemExit("Expected the test account to get the worker databases before the HTTP checks.")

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
        or host_audit.get("if") != "matrix.resolution == 'latest' && env.CACHE_ONLY != 'true'"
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
    if step.get("if") != "env.CACHE_ONLY != 'true'" or step.get("working-directory") != repository or env.get("HTTP_TEST_PEST_PHP") != "php8.5":
        raise SystemExit(f"Expected Pest on PHP 8.5 from the repository, in each run: {step.get('name')}")
    if env.get("HTTP_TEST_WORK") != "${{ runner.temp }}" or not env.get("HTTP_TEST_BOOKSTACK"):
        raise SystemExit(f"Expected the work folders in the runner temp folder: {step.get('name')}")
    if env.get("HTTP_TEST_MODULE_ZIP") != f"{release_folder}/{zip_output}" \
            or env.get("HTTP_TEST_MODULE_ZIP_SHA256") != sha256_output:
        raise SystemExit(f"Expected the install of the release ZIP of the job and its SHA-256: {step.get('name')}")

lock_steps = steps[steps.index(data_loss_steps[0]) + 1:]
if not any('cmp bookstack/composer.lock "$RUNNER_TEMP/host-installed.lock"' in step.get("run", "") for step in lock_steps):
    raise SystemExit("Expected a check of the host lock file after the HTTP checks.")


# The work folders of the probe have a space in their name, as a checkout under "Dev Factory/".
# The CI paths have no space and would not show a path that stops at the first space.
WORK_PREFIX = "bookstack workflow "

# A run-installed.sh that gives a worker instance to the slot of the worker, then waits for the stop file.
# Like the real script, it prints the work folder. The instance has a server log in run/bookstack.log, as
# php -S writes it: connection lines, a notice that is no failure, and a fatal error when the server stops.
# The server stops on SIGTERM, as a server that a signal or a fatal error ends, and ends with the stop file.
STUB_INSTANCE = """#!/usr/bin/env bash
set -euo pipefail
slot=$(basename "$BSFM_HTTP_WORKER_SLOT" .json)
echo "worker log mode=$1 slot=$slot"
instance=$(mktemp -d "$STUB_WORK/instance-$1.XXXXXX")
echo "Work folder: $instance"
mkdir "$instance/run"
log="$instance/run/bookstack.log"
printf '%s\\n' '[Tue Dec 29 00:00:00 2026] 127.0.0.1:50000 Accepted' \\
    '[Tue Dec 29 00:00:00 2026] 127.0.0.1:50000 [404]: GET /missing - No such file or directory' \\
    '[Tue Dec 29 00:00:00 2026] 127.0.0.1:50000 Closing' > "$log"
(
    trap 'echo "PHP Fatal error: stopped server mode=$1 slot=$slot" >> "$log"; exit 1' TERM
    while [[ ! -e "$BSFM_HTTP_STOP" ]]; do
        sleep .05
    done
) &
echo $! > "$instance/run/bookstack.pid"
printf '%s %s\\n' "$1" "$BSFM_HTTP_WORKER_SLOT" >> "$STUB_WORK/instances"
ln -s "$instance" "$BSFM_HTTP_WORKER_SLOT"
wait
"""
# A Pest PHP that fails when its mode does not run at the same time as the other mode,
# or when the cache folder of the mutation plugin is missing. Each Pest worker
# creates this folder after an is_dir() test, and two workers can both find it missing.
STUB_PEST = """#!/usr/bin/env bash
set -euo pipefail
cache=vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache
if [[ ! -d $cache ]]; then
    echo "Pest started before $cache existed." >&2
    exit 43
fi
mode=$HTTP_TEST_ROUTE_CACHE
touch "$STUB_WORK/started-$mode"
for _ in {1..100}; do
    [[ -e "$STUB_WORK/started-$((1 - mode))" ]] && break
    sleep .1
done
if [[ ! -e "$STUB_WORK/started-$((1 - mode))" ]]; then
    echo "HTTP mode $mode ran alone." >&2
    exit 42
fi
echo "stub Pest route_cache=$mode fixtures=$HTTP_TEST_FIXTURES_DIR $*"
if [[ "$STUB_FAIL_MODE" == "$mode" ]]; then
    # The servers of the failed mode stop during the suite. Wait until each one has logged why.
    for slot in "$HTTP_TEST_FIXTURES_DIR"/*.json; do
        kill -TERM "$(cat "$slot/run/bookstack.pid")"
        until grep -q 'Fatal error' "$slot/run/bookstack.log"; do
            sleep .05
        done
    done
    exit 1
fi
"""


def run_http_step(step: dict, fail_mode: str) -> tuple[subprocess.CompletedProcess, list[str]]:
    """Runs the HTTP step as GitHub runs a bash step, with the real scripts/run-parallel.sh and stub instances.

    Gives the result and the mode and slot of each worker instance.
    """
    with tempfile.TemporaryDirectory(prefix=WORK_PREFIX) as work:
        folder = Path(work, step["working-directory"])
        files = {runner: STUB_INSTANCE, "pest-php": STUB_PEST}
        for name, content in files.items():
            (folder / name).parent.mkdir(parents=True, exist_ok=True)
            (folder / name).write_text(content, encoding="utf-8")
            (folder / name).chmod(0o755)
        (folder / "scripts").mkdir()
        for name in ("run-parallel.sh", "bench-workers.sh"):
            (folder / "scripts" / name).write_bytes((ROOT / "scripts" / name).read_bytes())
            (folder / "scripts" / name).chmod(0o755)
        script = Path(work, "step.sh")
        script.write_text(step["run"], encoding="utf-8")
        env = {name: "fixture" for name in step.get("env", {})}
        env.update(PATH=os.environ["PATH"], RUNNER_TEMP=work, STUB_WORK=work, STUB_FAIL_MODE=fail_mode,
                   HTTP_TEST_PEST_PHP=str(folder / "pest-php"), HTTP_TEST_PROCESSES=step["env"]["HTTP_TEST_PROCESSES"])
        result = subprocess.run(
            ["bash", "--noprofile", "--norc", "-eo", "pipefail", str(script)],
            cwd=folder, env=env, capture_output=True, text=True, check=False, timeout=120,
        )
        instances = Path(work, "instances")
        return result, instances.read_text(encoding="utf-8").splitlines() if instances.is_file() else []


def both_modes_started(output: str) -> bool:
    return "ran alone" not in output and all(f"stub Pest route_cache={mode} " in output for mode in "01")


http_step = http_steps[0]
workers = int(http_step["env"]["HTTP_TEST_PROCESSES"])
for mode in ("0", "1"):
    failed, _ = run_http_step(http_step, mode)
    if failed.returncode == 0 or not both_modes_started(failed.stdout):
        raise SystemExit(f"A failed HTTP mode {mode} must fail the step, after both modes started:\n{failed.stdout}\n{failed.stderr}")
    # The server log of a worker shows why its server stopped: show the lines that tell it, of each worker of the
    # failed mode and of no other mode, and no connection line or status line below 500.
    output = failed.stdout + failed.stderr
    shown = sorted(re.findall(r"^PHP Fatal error: stopped server mode=(\d) slot=(\d+)$", output, re.M))
    if shown != [(mode, str(worker)) for worker in range(1, workers + 1)]:
        raise SystemExit(f"Expected the server log lines of the {workers} workers of the failed HTTP mode {mode}, and no other: {shown}\n{failed.stderr}")
    if re.search(r"Accepted|Closing|\[404\]", output):
        raise SystemExit(f"Expected no connection line and no status line below 500 from the server logs:\n{output}")
passed, instances = run_http_step(http_step, "")
if re.search(r"Fatal error|Accepted", passed.stdout + passed.stderr):
    raise SystemExit(f"Expected no server log when both HTTP modes pass:\n{passed.stdout}\n{passed.stderr}")
if passed.returncode != 0 or not both_modes_started(passed.stdout):
    raise SystemExit(f"Expected both HTTP modes to pass at the same time:\n{passed.stdout}\n{passed.stderr}")
if sorted(line.split(maxsplit=1)[0] for line in instances) != ["0"] * workers + ["1"] * workers \
        or len({line.split(maxsplit=1)[1] for line in instances}) != 2 * workers:
    raise SystemExit(f"Expected one BookStack instance for each worker of each mode: {instances}")

# A build-release.php that writes a fixture ZIP, as the real script writes its files.
FAKE_BUILD = """<?php
[, , $output] = $argv;
mkdir($output, 0755, true);
$zip = 'bookstack-full-mcp-v0.0.0.zip';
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
    with tempfile.TemporaryDirectory(prefix=WORK_PREFIX) as work:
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
