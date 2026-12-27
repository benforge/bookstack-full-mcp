"""Check the BookStack API baseline and drift report without a live host."""

import json
import subprocess
import tempfile
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
WATCH = ROOT / "scripts/bookstack-watch.py"
BASELINE = ROOT / "tests/Fixtures/bookstack-api.json"
FILES = ["app/Api/ApiTokenGuard.php", "app/Http/Middleware/ApiAuthenticate.php", "app/Users/UserRepo.php"]


class BookStackWatch(TestCase):
    def test_pinned_inventory(self):
        data = json.loads(BASELINE.read_text())
        self.assertEqual(data["version"], "v26.12.1")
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

        before = {"version": "v26.12.1", "files": {}, "routes": {
            "POST /api/books": create("string"), "GET /api/books": {"action": "Books@list", "rules": {}},
        }}
        after = {"version": "v27.01", "files": {}, "routes": {
            "POST /api/books": create("required"), "GET /api/pages": {"action": "Pages@list", "rules": {}},
        }}
        result = self.compare(before, after)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("Added: `GET /api/pages`", result.stdout)
        self.assertIn("Modified: `POST /api/books`", result.stdout)
        self.assertIn("Removed: `GET /api/books`", result.stdout)
        result = self.compare(before, {**before, "version": "v27.01"})
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("No changes", result.stdout)

    def test_file_changes_alone_fail_the_check(self):
        before = {"version": "v26.12.1", "files": dict.fromkeys(FILES, "old"), "routes": {}}
        result = self.compare(before, {**before, "files": dict.fromkeys(FILES, "new")})
        self.assertEqual(result.returncode, 1, result.stderr)
        for path in FILES:
            self.assertIn(path, result.stdout)


if __name__ == "__main__":
    main()
