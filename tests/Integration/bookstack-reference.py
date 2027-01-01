"""Check the BookStack reference in a checkout or the CI source archive."""

import json
import os
import re
import runpy
import subprocess
import tempfile
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
BASELINE = ROOT / "tests/Fixtures/bookstack-api.json"
SCRIPT = ROOT / "scripts/bookstack-watch.py"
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
                content = re.split(r"^## v\d+\.\d+\.\d+\s*$", content, maxsplit=1, flags=re.M)[0]
            for number, line in enumerate(content.splitlines(), 1):
                if REFERENCE["version"] in line or REFERENCE["commit"] in line:
                    duplicates.append(f"{path.relative_to(ROOT)}:{number}")
        self.assertFalse(duplicates, f"Use {BASELINE.name} in " + ", ".join(duplicates))

    def test_reference_has_a_stable_tag_and_full_commit(self):
        self.assertIsNotNone(runpy.run_path(str(SCRIPT))["STABLE"].fullmatch(REFERENCE["version"]))
        self.assertRegex(REFERENCE["commit"], r"^[0-9a-f]{40}$")

    def test_workflows_select_the_host_before_installation(self):
        for name, key in [("bookstack", "host"), ("conformance", "conformance")]:
            with self.subTest(name=name):
                path = ROOT / f".github/workflows/{name}.yml"
                workflow = yaml.load(path.read_text(), Loader=yaml.BaseLoader)
                option = workflow["on"]["workflow_dispatch"]["inputs"]["bookstack"]
                self.assertEqual(option["type"], "string")
                self.assertEqual(option["default"], "")
                jobs = workflow["jobs"]
                self.assertEqual(jobs[key]["env"]["CACHE_ONLY"], "${{ needs.previous.outputs.reuse }}")
                steps = jobs[key]["steps"]
                select = steps[1]
                self.assertEqual(select["id"], "bookstack")
                self.assertEqual(select["env"], {"BOOKSTACK_TAG": "${{ inputs.bookstack }}"})
                self.assertEqual(select["run"], "python3 scripts/bookstack-watch.py resolve")
                self.assertEqual(select["working-directory"], "bookstack-full-mcp")
                self.assertNotIn("if", select)
                restore = next(s for s in steps if s.get("id") == "composer-restore")
                self.assertIn("bookstack-${{ steps.bookstack.outputs.commit }}-", restore["with"]["key"])
                fetch = next(s for s in steps if s.get("name") == "Fetch BookStack")
                self.assertEqual(fetch["if"], "env.CACHE_ONLY != 'true' || steps.composer-restore.outputs.cache-hit != 'true'")
                self.assertEqual(fetch["env"], {
                    "BOOKSTACK_VERSION": "${{ steps.bookstack.outputs.version }}",
                    "BOOKSTACK_COMMIT": "${{ steps.bookstack.outputs.commit }}",
                })
                target = "bookstack-source" if name == "bookstack" else "bookstack"
                self.assertEqual(fetch["run"].splitlines()[0],
                                 f"python3 bookstack-full-mcp/scripts/bookstack-watch.py fetch {target}")
                self.assertLess(steps.index(fetch), next(i for i, s in enumerate(steps)
                                                        if s.get("name", "").startswith("Install")))
                for step in steps:
                    self.assertNotIn("inputs.bookstack", step.get("run", ""))

    def test_update_writes_the_full_inventory_and_reproduces_the_reference(self):
        write = runpy.run_path(str(SCRIPT))["write_reference"]
        with tempfile.TemporaryDirectory() as folder:
            target = Path(folder, "reference.json")
            inventory = {key: REFERENCE[key] for key in ("version", "routes", "files")}
            write(target, REFERENCE["version"], REFERENCE["commit"], inventory)
            self.assertEqual(target.read_bytes(), BASELINE.read_bytes())
            candidate = {"version": "v14.11", "routes": {"GET /api/books": {"rules": []}},
                         "files": {"app/Books.php": "a" * 64}}
            write(target, candidate["version"], "b" * 40, candidate)
            expected = {**candidate, "commit": "b" * 40}
            self.assertEqual(json.loads(target.read_text()), expected)
            with self.assertRaisesRegex(SystemExit, "Expected BookStack"):
                write(target, "v14.12", REFERENCE["commit"], candidate)
            self.assertEqual(json.loads(target.read_text()), expected)

    def test_fetch_pinned_commit_and_manual_tag(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            upstream = root / "upstream"
            subprocess.run(["git", "init", "-q", upstream], check=True)
            git = ["git", "-C", upstream, "-c", "user.name=fixture", "-c", "user.email=test@example.com"]
            tag = "v14.12"
            (upstream / "version").write_text(tag + "\n")
            subprocess.run([*git, "add", "version"], check=True)
            subprocess.run([*git, "commit", "-qm", "release"], check=True)
            subprocess.run([*git, "tag", "-am", "release", tag], check=True)
            commit = subprocess.check_output([*git, "rev-parse", "HEAD"], text=True).strip()
            output, summary = root / "output", root / "summary"
            env = dict(os.environ, GITHUB_OUTPUT=str(output), GITHUB_STEP_SUMMARY=str(summary),
                       GIT_CONFIG_COUNT="1", GIT_CONFIG_KEY_0=f"url.{upstream}.insteadOf",
                       GIT_CONFIG_VALUE_0="https://github.com/BookStackApp/BookStack.git")

            def command(*args, **values):
                return subprocess.run(["python3", SCRIPT, *args], env={**env, **values},
                                      capture_output=True, text=True, cwd=root)

            for value, error in [("main", "Invalid stable tag"), ("v14.12\nx", "Invalid stable tag"),
                                 ("v14.11", "Unknown BookStack tag")]:
                result = command("resolve", BOOKSTACK_TAG=value)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(error, result.stderr)
                self.assertFalse(output.exists())
            for value, expected in [("", REFERENCE), (tag, {"version": tag, "commit": commit})]:
                result = command("resolve", BOOKSTACK_TAG=value)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(output.read_text(), f"version={expected['version']}\ncommit={expected['commit']}\n")
                output.unlink()
            result = command("fetch", "bookstack", BOOKSTACK_VERSION=tag, BOOKSTACK_COMMIT=commit)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertIn(f"bookstack/version = {tag}", result.stdout)
            self.assertIn(tag, summary.read_text())
            self.assertEqual(subprocess.check_output(["git", "-C", root / "bookstack", "rev-parse", "HEAD"],
                                                     text=True).strip(), commit)
            result = command("fetch", "wrong", BOOKSTACK_VERSION="v14.11", BOOKSTACK_COMMIT=commit)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("Expected BookStack v14.11", result.stderr)


if __name__ == "__main__":
    main()
