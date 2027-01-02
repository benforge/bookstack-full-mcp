import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

import yaml


root = Path(__file__).resolve().parents[2]
workflow_path = root / ".github/workflows/composer.yml"
if not workflow_path.is_file():
    raise SystemExit("Missing Composer workflow.")

workflow = yaml.load(workflow_path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)
# tests/Integration/ci-triggers.py checks the events that run the workflow.

job = workflow["jobs"]["check"]
strategy = job["strategy"]
if strategy["matrix"]["resolution"] != ["locked", "lowest", "latest"] or strategy["fail-fast"] != "false":
    raise SystemExit("Expected independent locked, lowest and latest Composer jobs.")
steps = job["steps"]
commands = "\n".join(step.get("run", "") for step in steps)
if "git archive HEAD" not in commands or "composer check" not in commands:
    raise SystemExit("Expected the full harness in a disposable copy.")
full_check = next(step for step in steps if "composer check" in step.get("run", ""))
if full_check["run"].strip().splitlines()[-1] != "composer check -v":
    raise SystemExit("Expected composer check as the last command of the disposable copy.")
if "mutation" in commands or "MUTATION_BATCHES" in job.get("env", {}):
    raise SystemExit("Expected the harness jobs to run no mutation batch.")

# tests/Integration/ci-triggers.py checks the batches and the jobs of each event.
plan = workflow["jobs"]["batches"]
plan_step = next(step for step in plan["steps"] if step.get("id") == "plan")
if plan["outputs"] != {"batches": "${{ steps.plan.outputs.batches }}"} or plan_step["run"].strip() != "scripts/ci-mutation.sh":
    raise SystemExit("Expected one job that checks the mutation manifest and gives the batches of the run.")
mutation = workflow["jobs"]["mutation"]
mutation_strategy = mutation["strategy"]
if set(mutation["needs"]) != {"previous", "batches"} or mutation_strategy["fail-fast"] != "false" or mutation_strategy["matrix"] != {
        "batch": "${{ fromJSON(needs.batches.outputs.batches) }}", "resolution": ["locked", "lowest", "latest"]}:
    raise SystemExit("Expected one mutation job for each batch of the run and each resolution, after the manifest check.")
mutation_steps = mutation["steps"]
mutation_commands = "\n".join(step.get("run", "") for step in mutation_steps)
mutation_run = next(step for step in mutation_steps if "composer mutation" in step.get("run", ""))
if mutation_run["run"].strip().splitlines()[-1] != 'composer mutation -v -- "$MUTATION_BATCH"' \
        or mutation_run["env"].get("MUTATION_BATCH") != "${{ matrix.batch }}" or "composer check" in mutation_commands:
    raise SystemExit("Expected each mutation job to run its batch only, in a disposable copy.")
if mutation_run["env"].get("HTTP_TEST_PROCESSES") != "4":
    raise SystemExit("Expected each mutation job to give the 4 CPUs of the runner to its batch.")
# The mutation jobs install the harness and the host as the harness jobs do.
for name in ("Install the locked BookStack host", "Allow the test account to create worker databases",
             "Restore the Composer cache of package archives", "Check the Composer cache of package archives",
             "Check that the repository lock file did not change"):
    if [step for step in steps if step.get("name") == name] != [step for step in mutation_steps if step.get("name") == name]:
        raise SystemExit(f"Expected the same step in the harness and mutation jobs: {name}")
if {key: value for key, value in full_check["env"].items() if key != "HTTP_TEST_PROCESSES"} \
        != {key: value for key, value in mutation_run["env"].items() if key not in ("HTTP_TEST_PROCESSES", "MUTATION_BATCH")}:
    raise SystemExit("Expected the mutation jobs to use the host and database settings of the harness jobs.")
if mutation.get("services") != job.get("services") or any("actions/cache/save@" in step.get("uses", "") for step in mutation_steps):
    raise SystemExit("Expected the MySQL service of the harness jobs, and no cache save, in the mutation jobs.")
inputs = workflow["on"]["workflow_dispatch"]["inputs"]
expected_inputs = {
    "mutation": {"type": "string", "required": "false", "default": ""},
}
for name, expected in expected_inputs.items():
    if {key: value for key, value in inputs.get(name, {}).items() if key != "description"} != expected:
        raise SystemExit(f"Expected the manual input {name}: {expected}")
for page in ("https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputs",
             "https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategymax-parallel",
             "https://docs.github.com/en/actions/how-tos/write-workflows/choose-what-workflows-do/run-job-variations",
             "https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#context-availability"):
    if page not in workflow_path.read_text(encoding="utf-8"):
        raise SystemExit(f"Expected the workflow to cite {page}")
if "MUTATION_BATCHES" not in plan.get("env", {}):
    raise SystemExit("Expected the mutation batches in the manifest check.")
http_env = full_check.get("env", {})
http_variables = {"HTTP_TEST_BOOKSTACK", "HTTP_TEST_WORK", "DB_HOST", "DB_PORT",
                  "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD"}
if not http_variables <= http_env.keys() or "mysql" not in job.get("services", {}):
    raise SystemExit("Expected the full harness to use a disposable BookStack host and MySQL database.")
if not any(step.get("env", {}).get("COMPOSER_RESOLUTION") == "${{ matrix.resolution }}" for step in steps):
    raise SystemExit("Expected each job to use its own resolution.")

if "continue-on-error" in job or any("continue-on-error" in step for step in steps):
    raise SystemExit("Expected a dependency or harness failure to fail the job.")

if workflow["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected read-only access to repository contents.")

with tempfile.TemporaryDirectory() as work:
    fixture = Path(work)
    (fixture / "composer.json").write_text(json.dumps({
        "name": "fixture/incompatible-harness",
        "require": {"php": ">=99"},
        "repositories": [{"packagist.org": False}],
    }), encoding="utf-8")
    env = dict(os.environ, COMPOSER_RESOLUTION="lowest", COMPOSER_HOME=str(fixture / "composer-home"))
    result = subprocess.run(
        [root / "scripts/ci-composer.sh", "harness"],
        cwd=fixture, env=env, capture_output=True, text=True, check=False,
    )
    if result.returncode != 2 or "requires php >=99" not in result.stderr or (fixture / "composer.lock").exists():
        raise SystemExit(f"Expected Composer to reject the fixture and leave it without a lock:\n{result.stderr}")
    print("Incompatible fixture: Composer rejected PHP >=99 with exit code 2 and no lock file.")

manifest = json.loads((root / "composer.json").read_text(encoding="utf-8"))
check = manifest["scripts"]["check-steps"]
if "@markers" not in check:
    raise SystemExit("Expected composer check to reject suppression markers.")
if "@check-standalone" not in check:
    raise SystemExit("Expected composer check to run the standalone checks.")
# Each file of tests/Integration is a standalone check or needs a host or a test environment.
standalone_checks = {
    "badges-workflow.py", "server-json.py", "site-preview.py",
    "bookstack-watch.py", "bookstack-workflow.py", "build-failures.py", "ci-security.py", "ci-triggers.py", "composer-cache.py", "composer-workflow.py",
    "conformance-runner.py", "conformance-workflow.py", "contributing.py", "demo-bench.py", "demo-privacy.py", "integrate.py", "release-replay.py",
    "test-doubles.sh",
    "testbench-vendor.py",
}
environment_checks = {
    "architecture-harness.sh", "check-policy.sh", "coverage-harness.sh", "coverage-http.py", "harness-lock.sh", "http-harness.sh",
    "marker-harness.sh", "parallel-http.sh", "php-harness.sh", "provision-worktree.sh", "release-provenance.py",
    "run-installed.sh", "script-analysis.sh", "source-bounds.sh",
}
integration_files = {path.name for path in (root / "tests/Integration").iterdir() if path.is_file()}
if standalone_checks & environment_checks or standalone_checks | environment_checks != integration_files:
    raise SystemExit("Expected each file of tests/Integration in exactly one group. In two groups: "
                     f"{sorted(standalone_checks & environment_checks)}. Not in one group or not a file: "
                     f"{sorted(integration_files ^ (standalone_checks | environment_checks))}")
interpreters = {".py": "python3", ".sh": "bash"}
interpreters["server-json.py"] = "python3 -I"
expected_standalone = sorted(
    f"{interpreters.get(name, interpreters[Path(name).suffix])} tests/Integration/{name}" for name in standalone_checks
)
if sorted(manifest["scripts"]["check-standalone"]) != expected_standalone:
    raise SystemExit(f"Expected composer check-standalone to run exactly the standalone checks: {expected_standalone}")
if "@bounds" not in check:
    raise SystemExit("Expected composer check to enforce the source bounds.")
if "@insights" not in check or "@coverage" not in check:
    raise SystemExit("Expected composer check to run PHP Insights and the combined coverage check.")
if "@mutation" in check or manifest["scripts"]["mutation"] != ["Composer\\Config::disableProcessTimeout",
                                                              "scripts/check-mutation.sh"]:
    raise SystemExit("Expected composer mutation, and not composer check, to run the mutation batches.")
coverage = manifest["scripts"].get("coverage", [])
if "scripts/check-coverage.sh" not in coverage:
    raise SystemExit("Expected composer coverage to run the coverage harness.")
harness = (root / "scripts/check-coverage.sh").read_text(encoding="utf-8")
for command in ("--coverage-clover", "--parallel", "--processes=", "scripts/run-parallel.sh", "check-line-coverage.php"):
    if command not in harness:
        raise SystemExit(f"Coverage harness does not run {command}.")
http_runner = "".join((root / "scripts" / name).read_text(encoding="utf-8") for name in ("run-parallel.sh", "bench-workers.sh"))
for command in ("for mode in 0 1;", 'run-installed.sh "$mode"', "--parallel", "--processes="):
    if command not in http_runner:
        raise SystemExit(f"HTTP harness does not run {command}.")
if http_env.get("HTTP_TEST_PROCESSES") != "2":
    raise SystemExit("Expected 2 Pest workers for each HTTP mode, so that the two modes use the 4 CPUs of the runner.")
setup_php = next(step for step in steps if step.get("uses", "").startswith("shivammathur/setup-php@"))
if setup_php["with"].get("coverage") != "pcov":
    raise SystemExit("Expected PCOV in each Composer matrix job.")
minimum_tools = {"phpstan/phpstan": "^2.4.1", "rector/rector": "^2.9.7"}
wrong_tools = [
    f"{tool}: expected {expected}, found {manifest['require-dev'].get(tool)}"
    for tool, expected in minimum_tools.items()
    if manifest["require-dev"].get(tool) != expected
]
if wrong_tools:
    raise SystemExit("Expected tool constraints for the lowest harness job:\n" + "\n".join(wrong_tools))

# The slowest measured harness job took about 550 s outside both HTTP modes: see the measures in CONTRIBUTING.md.
JOB_TIME_OUTSIDE_HTTP_MODES = 550
coverage_script = (root / "scripts/check-coverage.sh").read_text(encoding="utf-8")
http_limits = re.findall(r"timeout --kill-after=\S+ (\d+)s scripts/run-parallel\.sh", coverage_script)
if len(http_limits) != 1:
    raise SystemExit("Expected one time limit for both HTTP modes in scripts/check-coverage.sh.")
job_limit = int(workflow["jobs"]["check"]["timeout-minutes"]) * 60
if job_limit < int(http_limits[0]) + JOB_TIME_OUTSIDE_HTTP_MODES:
    raise SystemExit(f"Expected the harness job limit ({job_limit} s) to allow the limit of both HTTP modes "
                     f"({http_limits[0]} s) plus {JOB_TIME_OUTSIDE_HTTP_MODES} s for the other steps.")

print("Composer workflow triggers, tool constraints, permissions, resolution verdict and time limits passed.")
