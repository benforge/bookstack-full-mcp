from pathlib import Path
import re
import subprocess

import yaml


workflow_path = Path(__file__).resolve().parents[2] / ".github/workflows/bookstack.yml"
if not workflow_path.is_file():
    raise SystemExit("Missing BookStack host workflow for PHP 8.3, 8.4 and 8.5.")

source = workflow_path.read_text(encoding="utf-8")
workflow = yaml.load(source, Loader=yaml.BaseLoader)
if workflow["on"] != {"pull_request": "", "push": {"branches": ["main"]}}:
    raise SystemExit("Expected all pull requests and pushes to main only.")

job = workflow["jobs"]["host"]
if job["permissions"] != {} or re.search(r"\bsecrets\s*[.\[]", source):
    raise SystemExit("Expected a host job without token permissions or secrets.")

strategy = job["strategy"]
if strategy["matrix"]["php"] != ["8.3", "8.4", "8.5"] or strategy["fail-fast"] != "false":
    raise SystemExit("Expected an independent verdict for each supported PHP version.")

if not job["services"].get("mysql") or job["runs-on"] != "ubuntu-24.04":
    raise SystemExit("Expected a fresh MySQL service on a GitHub-hosted runner.")

steps = job["steps"]
for step in steps:
    if "uses" in step and not re.fullmatch(r"[^@]+@[0-9a-f]{40}", step["uses"]):
        raise SystemExit(f"Expected a full action SHA in {step['uses']}.")

php_setup = next(step for step in steps if step.get("uses", "").startswith("shivammathur/setup-php@"))
if php_setup["with"]["php-version"] != "${{ matrix.php }}":
    raise SystemExit("Expected setup-php to use each matrix version.")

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

print("BookStack host matrix, permissions and startup checks passed.")
