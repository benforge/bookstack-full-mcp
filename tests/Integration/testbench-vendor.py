"""Check that composer analyse links the Testbench vendor folder before PHPStan.

Larastan boots Testbench in each parallel PHPStan worker. When the link from the
Testbench application to the vendor folder is missing, each worker deletes the
link and creates it again, so a worker can read the link while another deletes
it. The steps of composer analyse before PHPStan must create the link in one
process. Run this file after composer install. It deletes the link first.
"""

import json
import os
import shlex
import subprocess
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
VENDOR = ROOT / "vendor"
LINK = VENDOR / "orchestra/testbench-core/laravel/vendor"
PHPSTAN = "phpstan analyse --no-progress"


def analyse_steps():
    steps = json.loads((ROOT / "composer.json").read_text(encoding="utf-8"))["scripts"]["analyse"]
    return steps if isinstance(steps, list) else [steps]


class TestbenchVendorLink(TestCase):
    def setUp(self):
        self.assertTrue((VENDOR / "autoload.php").is_file(), "Run composer install first.")

    def test_phpstan_runs_after_the_preparation(self):
        steps = analyse_steps()
        self.assertEqual(steps[-1], PHPSTAN)
        self.assertGreater(len(steps), 1, "No step of composer analyse runs before PHPStan.")

    def test_steps_before_phpstan_create_the_link(self):
        if LINK.is_symlink():
            LINK.unlink()
        self.assertFalse(os.path.lexists(LINK), f"{LINK} exists and is not a link.")
        for step in analyse_steps()[:-1]:
            with self.subTest(step=step):
                self.assertTrue(step.startswith("@php "), f"Unexpected step: {step}")
                subprocess.run(["php", *shlex.split(step.removeprefix("@php "))], cwd=ROOT, check=True)
        self.assertTrue(LINK.is_symlink(), f"Missing link: {LINK}")
        self.assertEqual(LINK.resolve(), VENDOR.resolve())
        self.assertTrue((LINK / "composer/installed.json").is_file())


if __name__ == "__main__":
    main()
