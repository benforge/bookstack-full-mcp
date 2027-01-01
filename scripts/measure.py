"""Save only completed stages of the disposable Composer run, even after a later failure."""
import json
import os
from pathlib import Path
import sys


def read(name):
    path = folder / f"{name}.json"
    return json.loads(path.read_text()) if path.exists() else None


stage = sys.argv[1]
folder = Path(os.environ.get("RUNNER_TEMP", "."))
if stage in ("analyse", "insights"):
    if os.environ.get("BADGE_INSIGHTS") and Path.cwd() == folder / "composer-harness":
        (folder / f"{stage}.passed").touch()
else:
    if stage == "mutation":
        result = {"counts": read("mutation")}
    else:
        coverage = read("coverage")
        result = {
            "coverage": coverage,
            "tests": coverage is not None,
            "phpstan": (folder / "analyse.passed").exists(),
            "insights": read("insights") if (folder / "insights.passed").exists() else None,
        }
    (folder / "measurement.json").write_text(json.dumps(result))
