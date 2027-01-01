"""Check the BookStack API baseline and drift report without a live host."""

import json
import os
import runpy
import subprocess
import tempfile
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
WATCH = ROOT / "scripts/bookstack-watch.py"
BASELINE = ROOT / "tests/Fixtures/bookstack-api.json"
FILES = ["app/Api/ApiTokenGuard.php", "app/Http/Middleware/ApiAuthenticate.php", "app/Users/UserRepo.php"]


class BookStackWatch(TestCase):
    def test_all_new_stable_tags_in_version_order(self):
        select = runpy.run_path(str(WATCH))["newer_tags"]
        tags = ["v17.01", "v16.12.1", "v16.12.10", "v17.02-beta", "release", "v16.12.2", "v16.09"]
        self.assertEqual(select(tags, "v16.12.1"), ["v16.12.2", "v16.12.10", "v17.01"])
        self.assertEqual(select(tags, "v17.01"), [])

    def test_manual_tag(self):
        with tempfile.TemporaryDirectory() as folder:
            output, summary = Path(folder, "output"), Path(folder, "summary")
            for tag in ("v17.01-rc1", "v16.09.3\nextra", "../main", "v16.09.3"):
                env = dict(os.environ, GITHUB_OUTPUT=str(output), GITHUB_STEP_SUMMARY=str(summary), TAG=tag)
                result = subprocess.run(["python3", WATCH, "tags"], env=env, text=True, capture_output=True)
                if tag == "v16.09.3":
                    self.assertEqual(result.returncode, 0, result.stderr)
                    self.assertEqual(output.read_text(), 'tags=["v16.09.3"]\n')
                    self.assertEqual(result.stdout, "Selected stable tag: v16.09.3\n")
                    self.assertEqual(summary.read_text(), result.stdout)
                else:
                    self.assertNotEqual(result.returncode, 0)
                    self.assertIn("Invalid stable tag", result.stderr)
                    self.assertFalse(output.exists())

    def test_compare_installs_the_extensions_that_bookstack_requires(self):
        workflow = ROOT / ".github/workflows/bookstack-watch.yml"
        job = yaml.load(workflow.read_text(), Loader=yaml.BaseLoader)["jobs"]["compare"]
        setup = next(s for s in job["steps"] if s.get("uses", "").startswith("shivammathur/setup-php@"))
        extensions = {name.strip() for name in setup["with"]["extensions"].split(",")}
        self.assertLessEqual({"fileinfo", "gd"}, extensions)

    def test_report_step_logs_the_summary_and_keeps_the_exit_code(self):
        workflow = ROOT / ".github/workflows/bookstack-watch.yml"
        job = yaml.load(workflow.read_text(), Loader=yaml.BaseLoader)["jobs"]["compare"]
        step = next(s for s in job["steps"] if s.get("name") == "Report API changes")
        self.assertEqual(step.get("shell", job["defaults"]["run"]["shell"]), "bash")
        candidate = json.loads(BASELINE.read_text())
        header = f"## BookStack v17.01 compared with {candidate['version']}\n\n"
        candidate["version"] = "v17.01"
        for code, report in [(0, "No changes.\n"), (1, "- Removed: `GET /api/docs.json`\n")]:
            with self.subTest(code=code), tempfile.TemporaryDirectory() as folder:
                if code:
                    del candidate["routes"]["GET /api/docs.json"]
                Path(folder, "api.json").write_text(json.dumps(candidate))
                summary = Path(folder, "summary")
                summary.write_text("Previous entry\n")
                env = dict(os.environ, RUNNER_TEMP=folder, GITHUB_STEP_SUMMARY=str(summary))
                result = subprocess.run(
                    ["bash", "--noprofile", "--norc", "-eo", "pipefail", "-c", step["run"]],
                    cwd=ROOT, env=env, text=True, capture_output=True,
                )
                self.assertEqual(result.returncode, code, result.stderr)
                self.assertEqual(result.stdout, header + report)
                self.assertEqual(summary.read_text(), "Previous entry\n" + result.stdout)

    def test_unknown_rule_fails_and_names_its_class_in_the_summary(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            summary = root / "summary"
            summary.write_text("Previous entry\n")
            # Exercise the inventory function with the Laravel rules from the harness.
            (root / "vendor").mkdir()
            (root / "vendor/autoload.php").write_text("<?php require getenv('AUTOLOAD');")
            (root / "bootstrap").mkdir()
            rule = r"Illuminate\Validation\Rules\File"
            (root / "bootstrap/app.php").write_text(f"<?php inventoryRule(new {rule}()); exit(0);")
            env = dict(os.environ, GITHUB_STEP_SUMMARY=str(summary), AUTOLOAD=str(ROOT / "vendor/autoload.php"))
            result = subprocess.run(["php", ROOT / "scripts/bookstack-inventory.php", root],
                                    env=env, text=True, capture_output=True)
            self.assertNotEqual(result.returncode, 0)
            message = f"Unsupported validation rule: {rule}"
            self.assertIn(message, result.stderr)
            self.assertEqual(summary.read_text(), f"Previous entry\n{message}\n")

    def test_pinned_inventory(self):
        data = json.loads(BASELINE.read_text())
        self.assertIsNotNone(runpy.run_path(str(WATCH))["STABLE"].fullmatch(data["version"]))
        self.assertEqual(set(data["files"]), set(FILES))
        self.assertEqual(len(data["routes"]), 85)
        route = data["routes"]["POST /api/users"]
        self.assertEqual(route["action"], r"BookStack\Users\Controllers\UserApiController@create")
        self.assertIn("email", route["rules"]["email"])
        self.assertIn("GET /api/docs.json", data["routes"])

    def compare(self, before, after):
        with tempfile.TemporaryDirectory() as folder:
            paths = [Path(folder, name) for name in ("before.json", "after.json")]
            for path, data in zip(paths, (before, after)):
                path.write_text(json.dumps(data))
            return subprocess.run(["python3", WATCH, "compare", *paths], capture_output=True, text=True)

    def test_report(self):
        def create(rule):
            return {"action": "Books@create", "rules": {"name": [rule]}}

        before = {"version": json.loads(BASELINE.read_text())["version"], "files": {}, "routes": {
            "POST /api/books": create("string"), "GET /api/books": {"action": "Books@list", "rules": {}},
        }}
        after = {"version": "v17.01", "files": {}, "routes": {
            "POST /api/books": create("required"), "GET /api/pages": {"action": "Pages@list", "rules": {}},
        }}
        result = self.compare(before, after)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("Added: `GET /api/pages`", result.stdout)
        self.assertIn("Modified: `POST /api/books`", result.stdout)
        self.assertIn("Removed: `GET /api/books`", result.stdout)
        result = self.compare(before, {**before, "version": "v17.01"})
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("No changes", result.stdout)

    def test_file_changes_alone_fail_the_check(self):
        before = {"version": json.loads(BASELINE.read_text())["version"], "files": dict.fromkeys(FILES, "old"), "routes": {}}
        result = self.compare(before, {**before, "files": dict.fromkeys(FILES, "new")})
        self.assertEqual(result.returncode, 1, result.stderr)
        for path in FILES:
            self.assertIn(path, result.stdout)


if __name__ == "__main__":
    main()
