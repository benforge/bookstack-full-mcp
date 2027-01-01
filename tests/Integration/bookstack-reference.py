"""Check the BookStack reference in a checkout or the CI source archive."""

import json
import os
import re
import subprocess
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
BASELINE = ROOT / "tests/Fixtures/bookstack-api.json"
REFERENCE = json.loads(BASELINE.read_text())


def sources():
    if (ROOT / ".git").exists():
        paths = subprocess.check_output(["git", "ls-files", "-z"], cwd=ROOT)
        for path in paths.decode().split("\0")[:-1]:
            yield ROOT / path
        return

    # CI extracts git archive HEAD, then installs dependencies.
    for directory, folders, files in os.walk(ROOT):
        folders[:] = [name for name in folders if name not in ("vendor", "node_modules")]
        for name in files:
            yield Path(directory, name)


class BookStackReference(TestCase):
    def test_only_the_inventory_pins_bookstack(self):
        duplicates = []
        for path in sources():
            if path == BASELINE:
                continue
            content = path.read_text(errors="replace")
            if path == ROOT / "CHANGELOG.md":
                # Published release notes preserve the versions tested at release time.
                content = re.split(r"^## v\d+\.\d+\.\d+\s*$", content, 1, re.M)[0]
            for number, line in enumerate(content.splitlines(), 1):
                if REFERENCE["version"] in line or REFERENCE.get("commit", "") and REFERENCE["commit"] in line:
                    duplicates.append(f"{path.relative_to(ROOT)}:{number}")
        self.assertFalse(duplicates, f"Use {BASELINE.name} in " + ", ".join(duplicates))


if __name__ == "__main__":
    main()
