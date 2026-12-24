from pathlib import Path

import yaml


workflow_path = Path(__file__).resolve().parents[2] / ".github/workflows/composer.yml"
if not workflow_path.is_file():
    raise SystemExit("Missing Composer workflow. Expected pull_request and push to main.")

workflow = yaml.load(workflow_path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)
events = workflow["on"]
if events.get("pull_request") != "" or events.get("push") != {"branches": ["main"]}:
    raise SystemExit("Expected all pull requests and pushes to main.")
if not events.get("schedule") or "workflow_dispatch" not in events:
    raise SystemExit("Expected a nightly run and a manual run of the Composer matrix.")

job = workflow["jobs"]["check"]
strategy = job["strategy"]
if strategy["matrix"]["resolution"] != ["locked", "lowest", "latest"] or strategy["fail-fast"] != "false":
    raise SystemExit("Expected independent locked, lowest and latest Composer jobs.")
steps = job["steps"]
commands = "\n".join(step.get("run", "") for step in steps)
if "git archive HEAD" not in commands or "composer check" not in commands:
    raise SystemExit("Expected the full harness in a disposable copy.")
if not any(step.get("env", {}).get("COMPOSER_RESOLUTION") == "${{ matrix.resolution }}" for step in steps):
    raise SystemExit("Expected each job to use its own resolution.")

if workflow["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected read-only access to repository contents.")

print("Composer workflow triggers and permissions passed.")
