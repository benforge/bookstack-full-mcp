"""Check that the ZIP build stops at the first file error."""

import json
import os
from pathlib import Path
import resource
import shutil
import signal
import subprocess
import tempfile
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]


def limit_writes():
    # The source files fit. The generated composer.json does not.
    signal.signal(signal.SIGXFSZ, signal.SIG_IGN)
    resource.setrlimit(resource.RLIMIT_FSIZE, (64, 64))


class BuildFailures(TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.work = Path(temp.name).resolve()
        self.repo = self.work / "repo"
        self.host = self.work / "host"
        (self.host / "vendor/composer").mkdir(parents=True)
        (self.host / "version").write_text("test")
        (self.host / "vendor/composer/installed.json").write_text('{"packages":[]}')
        (self.repo / "scripts").mkdir(parents=True)
        for script in ("build-release.php", "build-module.php"):
            shutil.copy(ROOT / "scripts" / script, self.repo / "scripts")
        (self.repo / "module/templates").mkdir(parents=True)
        (self.repo / "src").mkdir()
        for path in ("module/bookstack-module.json", "module/functions.php", "LICENSE"):
            (self.repo / path).write_text("test")
        (self.repo / "composer.json").write_text(json.dumps({
            "name": "test/module", "description": "test", "license": "MIT", "require": {}, "autoload": {},
        }))
        self.output = self.work / "out"

    def refusal(self, script, output, diagnostic, **options):
        result = subprocess.run(
            [shutil.which("php"), "-d", "display_errors=stderr", "-d", f"open_basedir={self.work}",
             f"scripts/build-{script}.php", self.host, output],
            cwd=self.repo, capture_output=True, text=True, timeout=5, env=dict(os.environ, PATH=str(self.work)),
            **options,
        )
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(diagnostic, result.stderr)
        self.assertNotIn("Module Composer resolution", result.stdout)

    def test_release_output(self):
        for args in (["init", "-q"], ["add", "."], ["-c", "user.name=test", "-c", "user.email=test@example.invalid",
                                                    "-c", "commit.gpgsign=false", "commit", "-qm", "fixture"]):
            subprocess.run(["git", *args], cwd=self.repo, check=True)
        # Even on a regression, never let git archive write /source.tar.
        git = self.work / "git"
        git.write_text(f'#!/bin/sh\ncase "$3" in status|rev-parse) exec "{shutil.which("git")}" "$@";; esac\nexit 2\n')
        git.chmod(0o700)
        for output, diagnostic in (
            ("", "The output folder cannot be empty"),
            (self.host / "version/out", "Cannot create"),
            (self.work / "missing/../out", "Cannot resolve"),
        ):
            with self.subTest(output=output):
                self.refusal("release", output, diagnostic)

    def test_module_directory(self):
        self.refusal("module", self.host / "version/out", "Cannot create")

    def test_module_copy(self):
        (self.repo / "LICENSE").unlink()
        self.refusal("module", self.output, "Cannot copy")

    def test_module_scan(self):
        templates = self.repo / "module/templates"
        templates.chmod(0)
        self.addCleanup(templates.chmod, 0o700)
        self.refusal("module", self.output, "Cannot list")

    def test_module_manifest(self):
        self.refusal("module", self.output, "Cannot write", preexec_fn=limit_writes)


if __name__ == "__main__":
    main()
