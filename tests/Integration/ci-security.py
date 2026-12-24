"""Check the zizmor workflow, the Dependabot configuration and the action pins.

Set ZIZMOR to the zizmor executable, or put zizmor on PATH. GH_TOKEN enables
the online audits. Without it, zizmor runs its offline audits only.
"""

import os
import re
import shutil
import subprocess
import tempfile
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / ".github/workflows"
ZIZMOR_WORKFLOW = WORKFLOWS / "zizmor.yml"
DEPENDABOT = ROOT / ".github/dependabot.yml"
WATCHED_PATHS = [".github/workflows/**", ".github/dependabot.yml"]
FULL_SHA_PIN = re.compile(r"^[\w.-]+/[\w./-]+@[0-9a-f]{40}$")

UNSAFE_WORKFLOW = """\
name: Unsafe fixture
on:
  pull_request_target:
permissions: write-all
jobs:
  greet:
    runs-on: ubuntu-24.04
    steps:
      - uses: actions/checkout@v4
      - run: echo "${{ github.event.pull_request.title }}"
"""

UNSAFE_DEPENDABOT = """\
version: 2
updates:
  - package-ecosystem: composer
    directory: /
    schedule:
      interval: weekly
    insecure-external-code-execution: allow
"""


def load(path):
    return yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)


def zizmor(target):
    executable = os.environ.get("ZIZMOR") or shutil.which("zizmor")
    if not executable:
        raise AssertionError("zizmor is not available. Set ZIZMOR or put zizmor on PATH.")
    command = [executable, "--color=never", "--persona=regular"]
    if not os.environ.get("GH_TOKEN"):
        command.append("--no-online-audits")
    return subprocess.run(command + ["--", str(target)], capture_output=True, text=True, check=False)


class ZizmorWorkflow(TestCase):
    def setUp(self):
        self.assertTrue(ZIZMOR_WORKFLOW.is_file(), "Missing .github/workflows/zizmor.yml")
        self.workflow = load(ZIZMOR_WORKFLOW)

    def test_runs_when_a_workflow_or_the_dependabot_configuration_changes(self):
        events = self.workflow["on"]
        self.assertEqual(sorted(events), ["pull_request", "push"])
        self.assertEqual(events["pull_request"], {"paths": WATCHED_PATHS})
        self.assertEqual(events["push"], {"branches": ["main"], "paths": WATCHED_PATHS})

    def test_has_no_permission_except_reading_contents(self):
        self.assertEqual(self.workflow["permissions"], {})
        jobs = self.workflow["jobs"]
        self.assertEqual(list(jobs), ["zizmor"])
        self.assertEqual(jobs["zizmor"]["permissions"], {"contents": "read"})

    def test_fails_on_findings_with_an_exact_zizmor_version(self):
        steps = self.workflow["jobs"]["zizmor"]["steps"]
        checkout = next(step for step in steps if step.get("uses", "").startswith("actions/checkout@"))
        self.assertEqual(checkout["with"]["persist-credentials"], "false")
        action = next(step for step in steps if step.get("uses", "").startswith("zizmorcore/zizmor-action@"))
        # Without Advanced Security, the action exits with the zizmor status.
        self.assertEqual(action["with"]["advanced-security"], "false")
        self.assertRegex(action["with"]["version"], r"^\d+\.\d+\.\d+$")


class Workflows(TestCase):
    def test_every_action_is_pinned_to_a_full_sha(self):
        for path in sorted(WORKFLOWS.glob("*.yml")):
            text = path.read_text(encoding="utf-8")
            for line in re.findall(r"^\s*(?:-\s+)?uses:\s*(.+)$", text, re.M):
                reference, _, comment = line.partition("#")
                with self.subTest(file=path.name, uses=reference.strip()):
                    self.assertRegex(reference.strip(), FULL_SHA_PIN)
                    self.assertRegex(comment.strip(), r"^v?\d", "Expected the version after the SHA")

    def test_every_job_has_read_access_at_most_and_no_privileged_trigger(self):
        for path in sorted(WORKFLOWS.glob("*.yml")):
            workflow = load(path)
            with self.subTest(file=path.name):
                self.assertFalse({"pull_request_target", "workflow_run"} & set(workflow["on"]))
            for name, job in workflow["jobs"].items():
                with self.subTest(file=path.name, job=name):
                    permissions = job.get("permissions", workflow.get("permissions"))
                    self.assertIsInstance(permissions, dict, "Expected explicit permissions for each job")
                    self.assertEqual(set(permissions.values()) - {"read"}, set())


class Dependabot(TestCase):
    def setUp(self):
        self.assertTrue(DEPENDABOT.is_file(), "Missing .github/dependabot.yml")
        self.configuration = load(DEPENDABOT)
        self.updates = {update["package-ecosystem"]: update for update in self.configuration["updates"]}

    def test_groups_updates_by_ecosystem(self):
        self.assertEqual(self.configuration["version"], "2")
        self.assertEqual(sorted(self.updates), ["composer", "github-actions"])
        for ecosystem, update in self.updates.items():
            with self.subTest(ecosystem=ecosystem):
                self.assertEqual(update["directory"], "/")
                self.assertEqual(update["groups"], {ecosystem: {"patterns": ["*"]}})

    def test_keeps_the_composer_constraints(self):
        self.assertEqual(self.updates["composer"]["versioning-strategy"], "lockfile-only")


class Zizmor(TestCase):
    def test_passes_on_the_repository_files(self):
        result = zizmor(ROOT)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_fails_on_fixtures_with_a_finding(self):
        fixtures = {
            "workflows/unsafe.yml": (UNSAFE_WORKFLOW, ["unpinned-uses", "template-injection"]),
            "dependabot.yml": (UNSAFE_DEPENDABOT, ["dependabot-execution"]),
        }
        for name, (content, audits) in fixtures.items():
            with self.subTest(fixture=name), tempfile.TemporaryDirectory() as folder:
                path = Path(folder) / ".github" / name
                path.parent.mkdir(parents=True)
                path.write_text(content, encoding="utf-8")
                result = zizmor(folder)
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
                for audit in audits:
                    self.assertIn(f"[{audit}]", result.stdout)


if __name__ == "__main__":
    main()
