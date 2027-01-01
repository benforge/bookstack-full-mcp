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

    def refusal(self, script, output, diagnostic, *arguments, **options):
        result = subprocess.run(
            [shutil.which("php"), "-d", "display_errors=stderr", "-d", f"open_basedir={self.work}",
             f"scripts/build-{script}.php", self.host, output, *arguments],
            cwd=self.repo, capture_output=True, text=True, timeout=5, env=dict(os.environ, PATH=str(self.work)),
            **options,
        )
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(diagnostic, result.stderr)
        self.assertNotIn("Module Composer resolution", result.stdout)

    def git_commit(self):
        for args in (["init", "-q"], ["add", "."], ["-c", "user.name=test", "-c", "user.email=test@example.invalid",
                                                    "-c", "commit.gpgsign=false", "commit", "-qm", "fixture"]):
            subprocess.run(["git", *args], cwd=self.repo, check=True)

    def test_release_output(self):
        self.git_commit()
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

    def test_release_evidence_write(self):
        # The fake build scripts come from the commit, as in a real build.
        # The fake check makes the target of the write a folder, so the write fails.
        (self.repo / "module/bookstack-module.json").write_text('{"version":"1.0.0"}')
        (self.repo / "scripts/build-module.php").write_text(
            "<?php mkdir($argv[2], 0755, true);\n")
        (self.repo / "scripts/zip-folder.php").write_text(
            "<?php file_put_contents($argv[2], 'zip');\n")
        for target in ("SHA256SUMS", "release.json"):
            with self.subTest(target=target):
                (self.repo / "scripts/check-module-zip.php").write_text(
                    "<?php mkdir(dirname($argv[1]) . '/" + target + "');\n"
                    "echo '{\"version\":\"1.0.0\"}';\n")
                self.git_commit()
                output = self.work / ("out-" + target)
                result = subprocess.run(
                    [shutil.which("php"), "-d", "display_errors=stderr", "scripts/build-release.php",
                     self.host, output],
                    cwd=self.repo, capture_output=True, text=True, timeout=20,
                )
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("Cannot write " + str(output) + "/" + target, result.stderr)
                self.assertNotIn('"module"', result.stdout)

    def test_build_keeps_the_release_versions_until_the_next_refresh(self):
        (self.repo / "tests/Fixtures").mkdir(parents=True)
        (self.repo / "tests/Fixtures/bookstack-api.json").write_text('{"version":"test"}')
        manifest = json.loads((self.repo / "composer.json").read_text())
        manifest.update(require={"test/runtime": "^1.0"}, autoload={"psr-4": {"Test\\": "src/"}})
        (self.repo / "composer.json").write_text(json.dumps(manifest))
        installed = self.host / "vendor/composer/installed.json"
        package = {"name": "test/host", "version_normalized": "1.0.0.0", "provide": {"test/api": "self.version"}}
        installed.write_text(json.dumps({"packages": [package]}))

        def publish(version):
            runtime = {"name": "test/runtime", "type": "metapackage", "version": version, "require": {"php": "^8.3"}}
            (self.work / "config.json").write_text(json.dumps({"repositories": [
                {"type": "package", "package": runtime}, {"packagist.org": False},
            ]}))

        def build(target):
            result = subprocess.run(
                ["php", "scripts/build-module.php", self.host, target], cwd=self.repo, capture_output=True,
                text=True, timeout=30, env=dict(os.environ, COMPOSER_HOME=str(self.work), COMPOSER_DISABLE_NETWORK="1"),
            )
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

        publish("1.0.0")
        build("--refresh-lock")
        release = self.repo / "release"
        lock = (release / "composer.lock").read_bytes()
        self.assertEqual(json.loads(lock)["platform-overrides"], {"php": "8.3.0"})
        self.assertEqual(json.loads((release / "composer.json").read_text())["replace"], {"test/host": "1.0.0.0"})

        # A later release appears in the repository. A compatibility run also changes the host.
        for index, version in enumerate(("1.0.0", "1.1.0", "1.1.0")):
            publish(version)
            if index == 2:
                (self.host / "version").write_text("another")
                package["version_normalized"] = "1.1.0.0"
                installed.write_text(json.dumps({"packages": [package]}))
            output = self.work / f"build-{index}"
            build(output)
            self.assertEqual((output / "composer.lock").read_bytes(), lock)
            packages = json.loads((output / "vendor/composer/installed.json").read_text())["packages"]
            self.assertEqual([(p["name"], p["version"]) for p in packages], [("test/runtime", "1.0.0")])

    def test_refresh_requires_the_reference_host(self):
        (self.repo / "tests/Fixtures").mkdir(parents=True)
        (self.repo / "tests/Fixtures/bookstack-api.json").write_text('{"version":"v1.2.3"}')
        self.refusal("module", "--refresh-lock", "Expected BookStack v1.2.3")
        self.assertFalse((self.repo / "release").exists())

    def test_module_requires_the_release_lock_before_composer_runs(self):
        self.refusal("module", self.output, "release/composer.lock")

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
        self.refusal("module", self.output, "Cannot write", "latest", preexec_fn=limit_writes)


if __name__ == "__main__":
    main()
