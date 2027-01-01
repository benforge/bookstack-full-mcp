"""Build a small site with real Git and npm processes, without registry access."""

import json
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest import TestCase, main

COMMAND = [sys.executable, Path(__file__).resolve().parents[2] / "scripts/site-preview.py"]
MAIN = "refs/remotes/origin/main"


class SitePreview(TestCase):
    def setUp(self):
        work = TemporaryDirectory()
        self.addCleanup(work.cleanup)
        root = Path(work.name)
        self.repo = root / "local repository"
        self.target = root / "preview"
        self.link = self.target / "www/bookstack-full-mcp"
        self.page = self.link / "index.html"
        self.events = root / "events"
        self.env = dict(os.environ, PREVIEW_REPO=str(self.repo), PREVIEW_TARGET=str(self.target),
                        EVENTS=str(self.events), npm_config_cache=str(root / "cache"), npm_config_offline="true")
        self.env.pop("PREVIEW_REF", None)
        self.target.mkdir()
        self.repo.mkdir()
        self.git("init", "-q", "-b", "main")
        self.write("site/index.md", "Home")
        self.write("docs/guide/index.md", "[Notes](../../Notes.md#start)")
        self.write("Notes.md", "Release")
        self.write("README.md", "Overview")
        self.write("site/package-lock.json", '{"lockfileVersion":3,"packages":{"":{}}}')
        self.build_script("mkdir -p .vitepress/dist && cat index.md ../docs/guide/index.md ../Notes.md > .vitepress/dist/index.html")
        self.commit()

    def git(self, *args):
        subprocess.run(["git", "-C", self.repo, *args], check=True)

    def write(self, name, content):
        path = self.repo / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content)

    def build_script(self, command):
        self.write("site/package.json", json.dumps({"scripts": {
            "postinstall": 'echo ci >> "$EVENTS"',
            "build": 'echo build >> "$EVENTS" && ' + command,
        }}))

    def commit(self, ref=MAIN):
        self.git("add", ".")
        self.git("-c", "user.name=benforge", "-c", "user.email=101741234+benforge@users.noreply.github.com",
                 "commit", "-qm", "test: change site inputs")
        self.git("update-ref", ref, "HEAD")

    def preview(self, success=True):
        result = subprocess.run(COMMAND, env=self.env, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode == 0, success, result.stdout + result.stderr)
        return result

    def test_builds_only_committed_files(self):
        self.write("site/index.md", "Uncommitted")
        self.preview()
        self.assertTrue(self.link.is_symlink())
        self.assertEqual(self.page.read_text(), "Home[Notes](../../Notes.md#start)Release")
        self.assertEqual(self.events.read_text().splitlines(), ["ci", "build"])

    def test_build_reads_the_root_readme(self):
        self.preview()
        before = self.link.readlink()
        self.build_script("mkdir -p .vitepress/dist && cat ../README.md > .vitepress/dist/index.html")
        self.commit()
        self.preview()
        self.assertNotEqual(before, self.link.readlink())
        self.assertEqual(self.page.read_text(), "Overview")

    def test_unchanged_ref_needs_no_npm(self):
        self.preview()
        tools = self.repo.parent / "tools"
        tools.mkdir()
        (tools / "git").symlink_to(shutil.which("git"))
        self.env["PATH"] = str(tools)
        self.preview()
        self.assertEqual(self.events.read_text().splitlines(), ["ci", "build"])

    def test_rebuilds_when_any_file_changes(self):
        self.preview()
        for path in ["site/index.md", "docs/guide/other.md", "Notes.md", "README.md"]:
            with self.subTest(path=path):
                before = self.link.readlink()
                self.write(path, "Changed")
                self.commit()
                self.preview()
                self.assertNotEqual(before, self.link.readlink())
        self.assertEqual(self.events.read_text().splitlines(), ["ci", "build"] * 5)

    def test_retries_failed_build_without_replacing_preview(self):
        self.preview()
        before = self.link.readlink()
        home = self.page.read_text()
        self.build_script("echo 'broken guide' >&2 && exit 1")
        self.commit()
        for _ in range(2):
            self.assertIn("broken guide", self.preview(success=False).stderr)
            self.assertEqual(self.link.readlink(), before)
            self.assertEqual(self.page.read_text(), home)

    def test_second_run_does_not_write_while_the_first_builds(self):
        self.build_script('touch "$EVENTS.ready" && timeout 20 head -n1 "$EVENTS.pipe" && mkdir -p .vitepress/dist && echo done > .vitepress/dist/index.html')
        self.commit()
        pipe = self.events.with_suffix(".pipe")
        os.mkfifo(pipe)
        with open(pipe, "r+b", buffering=0) as gate, subprocess.Popen(COMMAND, env=self.env) as first:
            try:
                deadline = time.monotonic() + 10
                while not self.events.with_suffix(".ready").exists():
                    self.assertIsNone(first.poll())
                    self.assertLess(time.monotonic(), deadline)
                    time.sleep(0.02)
                before = self.snapshot()
                self.preview()
                self.assertEqual(self.snapshot(), before)
            finally:
                gate.write(b"go\n")
                first.wait(timeout=10)
            self.assertEqual(first.returncode, 0)
        self.assertEqual(self.page.read_text().strip(), "done")

    def snapshot(self):
        return {p: p.lstat().st_mtime_ns for p in [self.target, *self.target.rglob("*")]}

    def test_keeps_the_two_latest_builds(self):
        pages = []
        for title in ["One", "Two", "Three"]:
            self.write("site/index.md", title)
            self.commit()
            self.preview()
            pages.append(self.page.resolve())
        self.assertFalse(pages[0].exists())
        self.assertTrue(pages[1].read_text().startswith("Two"))
        self.assertTrue(pages[2].read_text().startswith("Three"))

    def test_switches_to_candidate_and_back(self):
        self.write("site/index.md", "Candidate")
        self.commit("refs/heads/candidate")
        self.preview()
        self.assertTrue(self.page.read_text().startswith("Home"))
        self.env["PREVIEW_REF"] = "refs/heads/candidate"
        self.preview()
        self.assertTrue(self.page.read_text().startswith("Candidate"))
        del self.env["PREVIEW_REF"]
        self.preview()
        self.assertTrue(self.page.read_text().startswith("Home"))


if __name__ == "__main__":
    main()
