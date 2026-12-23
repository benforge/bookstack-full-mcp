from pathlib import Path

import yaml


workflow_path = Path(__file__).resolve().parents[2] / ".github/workflows/composer.yml"
if not workflow_path.is_file():
    raise SystemExit("Missing Composer workflow. Expected pull_request and push to main.")

workflow = yaml.load(workflow_path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)
events = workflow["on"]
if events != {"pull_request": "", "push": {"branches": ["main"]}}:
    raise SystemExit("Expected all pull requests and pushes to main only.")

if workflow["permissions"] != {"contents": "read"}:
    raise SystemExit("Expected read-only access to repository contents.")

print("Composer workflow triggers and permissions passed.")
