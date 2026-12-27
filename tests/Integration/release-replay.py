"""Run scripts/replay-release-zip.sh in a fixture checkout with stub suites.

The script must keep the absolute path of the ZIP that it got back and the
SHA-256 of the checked manifest. It must refuse another Git SHA or another ZIP
before the suites, run the suites of its checkout on these bytes, and check
SHA256SUMS in the folder of the ZIP before and after the suites.
"""

import hashlib
import json
import shlex
import shutil
import subprocess
import tempfile
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = "scripts/replay-release-zip.sh"
ZIP_NAME = "bookstack-full-mcp-v0.1.0-dev-fixture.zip"
SUITE_CALLS = [["0"], ["1"], ["0", "--", "tests/Http/bin/data-loss-mutation.sh"]]

# The stub suite logs its arguments, its folder and the ZIP that it gets.
# When the "tamper" file exists, it changes the ZIP, as a broken suite could.
STUB_SUITE = """#!/usr/bin/env bash
set -euo pipefail
log={log}
zip=${{HTTP_TEST_MODULE_ZIP:-}}
actual=
[ ! -f "$zip" ] || actual=$(sha256sum "$zip" | cut -d' ' -f1)
python3 -I -c 'import json, sys; print(json.dumps(sys.argv[1:]))' suite "$PWD" "$zip" \\
    "${{HTTP_TEST_MODULE_ZIP_SHA256:-}}" "$actual" "$@" >> "$log"
[ ! -e {tamper} ] || printf 'x' >> "$zip"
"""

STUB_CHECK = """<?php
file_put_contents({log}, json_encode(['check', getcwd(), $argv[1] ?? '']) . "\\n", FILE_APPEND);
echo json_encode(['files' => 1, 'uncompressed_bytes' => 9]), "\\n";
"""


def git(folder, *args):
    return subprocess.run(["git", "-C", str(folder), *args], check=True, capture_output=True, text=True).stdout.strip()


class ReleaseReplay(TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        base = Path(self.temp.name).resolve()
        self.log = base / "calls.jsonl"
        self.tamper = base / "tamper"
        self.other = base / "elsewhere"
        self.other.mkdir()

        self.checkout = base / "checkout"
        suite = self.checkout / "tests/Http/bin/run-installed.sh"
        suite.parent.mkdir(parents=True)
        suite.write_text(STUB_SUITE.format(log=shlex.quote(str(self.log)), tamper=shlex.quote(str(self.tamper))))
        suite.chmod(0o755)
        check = self.checkout / "scripts/check-module-zip.php"
        check.parent.mkdir()
        check.write_text(STUB_CHECK.format(log=var_export(str(self.log))))
        shutil.copy(ROOT / SCRIPT, self.checkout / SCRIPT)
        git(self.checkout, "init", "-q")
        git(self.checkout, "add", ".")
        git(self.checkout, "-c", "user.name=fixture", "-c", "user.email=fixture@example.invalid",
            "commit", "-q", "-m", "fixture")
        self.git_sha = git(self.checkout, "rev-parse", "HEAD")

        self.kept = base / "kept"
        self.kept.mkdir()
        self.write_candidate(b"fixture ZIP bytes", self.git_sha)
        self.zip_sha256 = self.sha256()

    def tearDown(self):
        self.temp.cleanup()

    def sha256(self):
        return hashlib.sha256((self.kept / ZIP_NAME).read_bytes()).hexdigest()

    def write_candidate(self, data, git_sha):
        (self.kept / ZIP_NAME).write_bytes(data)
        digest = self.sha256()
        (self.kept / "SHA256SUMS").write_text(f"{digest}  {ZIP_NAME}\n")
        (self.kept / "release.json").write_text(json.dumps({
            "git_sha": git_sha, "zip": ZIP_NAME, "zip_bytes": len(data), "zip_sha256": digest,
        }, indent=4) + "\n")

    def replay(self, cwd, **changes):
        values = {"kept": str(self.kept), "git_sha": self.git_sha, "zip_sha256": self.zip_sha256, **changes}
        result = self.run_script(cwd, values["kept"], values["git_sha"], values["zip_sha256"])
        calls = [json.loads(line) for line in self.log.read_text().splitlines()] if self.log.exists() else []
        self.log.unlink(missing_ok=True)
        return result, calls

    def run_script(self, cwd, *args):
        return subprocess.run([str(self.checkout / SCRIPT), *args], cwd=cwd,
                              capture_output=True, text=True, timeout=60)

    def assert_refused(self, result, calls):
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual([call for call in calls if call[0] == "suite"], [], "Expected no suite before the refusal")

    def test_runs_the_suites_of_the_checkout_on_the_kept_bytes(self):
        zip_path = str(self.kept / ZIP_NAME)
        for cwd in (self.checkout, self.other):
            with self.subTest(cwd=cwd.name):
                result, calls = self.replay(cwd)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(calls[0], ["check", str(self.kept), zip_path])
                suites = [call for call in calls if call[0] == "suite"]
                self.assertEqual([call[5:] for call in suites], SUITE_CALLS)
                for call in suites:
                    self.assertEqual(call[2:5], [zip_path, self.zip_sha256, self.zip_sha256])
                self.assertEqual(result.stdout.count(f"{ZIP_NAME}: OK"), 2,
                                 "Expected sha256sum -c SHA256SUMS before and after the suites")

    def test_refuses_a_missing_or_extra_argument(self):
        for args in ((), (str(self.kept), self.git_sha), (str(self.kept), self.git_sha, self.zip_sha256, "extra")):
            with self.subTest(count=len(args)):
                result = self.run_script(self.checkout, *args)
                self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
                self.assertIn("Usage:", result.stderr)
                self.assertFalse(self.log.exists(), "Expected no check and no suite")

    def test_refuses_another_git_sha(self):
        self.assert_refused(*self.replay(self.checkout, git_sha="0" * 40))

    def test_refuses_a_checkout_with_changes(self):
        (self.checkout / "scripts/check-module-zip.php").write_text("<?php\n")
        self.assert_refused(*self.replay(self.checkout))

    def test_refuses_a_checkout_whose_state_git_cannot_read(self):
        (self.checkout / "scripts/check-module-zip.php").write_text("<?php\n")
        index = self.checkout / ".git/index"
        index.write_bytes(index.read_bytes()[:20])
        result, calls = self.replay(self.checkout)
        self.assert_refused(result, calls)
        self.assertNotIn("Replay passed", result.stdout)

    def test_refuses_a_manifest_of_another_git_sha(self):
        self.write_candidate(b"fixture ZIP bytes", "1" * 40)
        self.assert_refused(*self.replay(self.checkout))

    def test_refuses_changed_zip_bytes(self):
        (self.kept / ZIP_NAME).write_bytes(b"other ZIP bytes")
        self.assert_refused(*self.replay(self.checkout))

    def test_refuses_another_zip_with_its_own_manifest(self):
        self.write_candidate(b"other ZIP bytes", self.git_sha)
        self.assert_refused(*self.replay(self.checkout))

    def test_fails_when_the_zip_changes_during_the_suites(self):
        self.tamper.touch()
        result, calls = self.replay(self.checkout)
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(len([call for call in calls if call[0] == "suite"]), 3)


def var_export(value):
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


if __name__ == "__main__":
    main()
