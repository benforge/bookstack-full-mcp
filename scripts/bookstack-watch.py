"""Report differences from the pinned BookStack API in a GitHub job summary."""

import json
import sys
from pathlib import Path


def compare(before, after):
    print(f"## BookStack {after['version']} compared with {before['version']}\n")
    changes = []
    for section in ("routes", "files"):
        old, new = before[section], after[section]
        for label, keys in (
            ("Added", new.keys() - old.keys()),
            ("Modified", {k for k in old.keys() & new.keys() if old[k] != new[k]}),
            ("Removed", old.keys() - new.keys()),
        ):
            changes.extend(f"- {label}: `{key}`" for key in sorted(keys))
    print("\n".join(changes) or "No changes.")
    return bool(changes)


if __name__ == "__main__":
    command, baseline, candidate = sys.argv[1:]
    if command != "compare":
        raise SystemExit("Expected compare BASELINE CANDIDATE")
    sys.exit(compare(json.loads(Path(baseline).read_text()), json.loads(Path(candidate).read_text())))
