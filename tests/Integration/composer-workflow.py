import json
import os
from pathlib import Path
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
# tests/Integration/ci-triggers.py checks the batches that scripts/ci-mutation.sh runs for each event.
if full_check["run"].strip().splitlines()[-2:] != ["composer check -v", "scripts/ci-mutation.sh"]:
    raise SystemExit("Expected composer check, then the mutation batches of the run, in the disposable copy.")
if "mutation" in commands.replace("scripts/ci-mutation.sh", ""):
    raise SystemExit("Expected scripts/ci-mutation.sh to start each mutation batch.")
inputs = workflow["on"]["workflow_dispatch"]["inputs"]
expected_inputs = {
    "mutation": {"type": "string", "required": "false", "default": ""},
    "coverage": {"type": "choice", "options": ["measure", "enforce"], "default": "measure"},
}
for name, expected in expected_inputs.items():
    if {key: value for key, value in inputs.get(name, {}).items() if key != "description"} != expected:
        raise SystemExit(f"Expected the manual input {name}: {expected}")
for page in ("https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputs",
             "https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#context-availability"):
    if page not in workflow_path.read_text(encoding="utf-8"):
        raise SystemExit(f"Expected the workflow to cite {page}")
if {"MUTATION_BATCHES", "COVERAGE_REFERENCE"} - job.get("env", {}).keys():
    raise SystemExit("Expected the batches and the coverage mode of the run in the job environment.")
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
check = manifest["scripts"]["check"]
if "@markers" not in check:
    raise SystemExit("Expected composer check to reject suppression markers.")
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
http_runner = (root / "scripts/run-parallel.sh").read_text(encoding="utf-8")
for command in ("for mode in 0 1;", 'run-installed.sh "$mode"', "--parallel", "--processes="):
    if command not in http_runner:
        raise SystemExit(f"HTTP harness does not run {command}.")
if http_env.get("HTTP_TEST_PROCESSES") not in {"1", "2"}:
    raise SystemExit("Expected an explicit budget for each HTTP mode in CI.")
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

print("Composer workflow triggers, tool constraints, permissions and resolution verdict passed.")
