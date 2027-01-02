"""Check the zizmor workflow, the Dependabot configuration and the action pins.

Set ZIZMOR to the zizmor executable, or put zizmor on PATH. GH_TOKEN enables
the online audits. Without it, zizmor runs its offline audits only. The local
runs use the persona and the collection options of the zizmor workflow.
"""

import json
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
CONFORMANCE = WORKFLOWS / "conformance.yml"
ZIZMOR_CONFIGURATIONS = ["zizmor.yml", "zizmor.yaml", ".github/zizmor.yml", ".github/zizmor.yaml"]
FULL_SHA_PIN = re.compile(r"^[\w.-]+/[\w./-]+@[0-9a-f]{40}$")
# The Dependabot entries, with their versioning strategy. Section versioning-strategy of
# https://docs.github.com/en/code-security/dependabot/working-with-dependabot/dependabot-options-reference
# lockfile-only keeps the constraints of composer.json. increase: "Always increase the minimum
# version requirement to match the new version." It writes the new version in place of an exact one.
DEPENDABOT_UPDATES = {
    ("github-actions", "/"): None,
    ("composer", "/"): "lockfile-only",
    ("composer", "/release"): "lockfile-only",
    ("npm", "/site"): "increase",
    ("npm", "/tests/Conformance"): "increase",
    ("npm", "/scripts/badges"): "increase",
}
EXACT_VERSION = re.compile(r"^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$")
# The folders that hold installed or generated files, not manifests of the repository.
SKIPPED_FOLDERS = {"node_modules", "vendor"}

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

VALID_WORKFLOW = """\
name: Valid fixture
on:
  push:
permissions: {}
jobs:
  check:
    runs-on: ubuntu-24.04
    permissions:
      contents: read
    steps:
      - run: echo checked
"""

UNREADABLE_DEPENDABOT = """\
version: 2
updates: [
"""

ADHOC_WORKFLOW = """\
name: Ad hoc fixture
on:
  push:
permissions: {}
jobs:
  check:
    runs-on: ubuntu-24.04
    permissions:
      contents: read
    steps:
      - run: npm install --ignore-scripts left-pad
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


def zizmor_action():
    steps = load(ZIZMOR_WORKFLOW)["jobs"]["zizmor"]["steps"]
    return next(step for step in steps if step.get("uses", "").startswith("zizmorcore/zizmor-action@"))


def zizmor(target):
    executable = os.environ.get("ZIZMOR") or shutil.which("zizmor")
    if not executable:
        raise AssertionError("zizmor is not available. Set ZIZMOR or put zizmor on PATH.")
    # The same options as action.sh of the pinned action, from the inputs of the workflow.
    inputs = zizmor_action().get("with", {})
    command = [executable, "--color=never", f"--persona={inputs.get('persona', 'regular')}",
               f"--collect={inputs.get('collect', 'default')}"]
    if inputs.get("strict-collection") == "true":
        command.append("--strict-collection")
    if not os.environ.get("GH_TOKEN") or inputs.get("online-audits", "true") != "true":
        command.append("--no-online-audits")
    return subprocess.run(command + ["--", str(target)], capture_output=True, text=True, check=False)


def write_fixtures(folder, fixtures):
    for name, content in fixtures.items():
        path = Path(folder) / ".github" / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding="utf-8")


class ZizmorWorkflow(TestCase):
    def setUp(self):
        self.assertTrue(ZIZMOR_WORKFLOW.is_file(), "Missing .github/workflows/zizmor.yml")
        self.workflow = load(ZIZMOR_WORKFLOW)

    def test_has_no_permission_except_reading_contents(self):
        self.assertEqual(self.workflow["permissions"], {})
        jobs = self.workflow["jobs"]
        self.assertEqual(list(jobs), ["previous", "zizmor"])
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
        for path in sorted(WORKFLOWS.glob("*.y*ml")):
            text = path.read_text(encoding="utf-8")
            for line in re.findall(r"^\s*(?:-\s+)?uses:\s*(.+)$", text, re.M):
                reference, _, comment = line.partition("#")
                with self.subTest(file=path.name, uses=reference.strip()):
                    self.assertRegex(reference.strip(), FULL_SHA_PIN)
                    self.assertRegex(comment.strip(), r"^v?\d", "Expected the version after the SHA")

    def test_only_the_badge_publisher_can_write(self):
        self.assertTrue((WORKFLOWS / "badges.yml").is_file())
        for path in WORKFLOWS.glob("*.y*ml"):
            workflow = load(path)
            self.assertFalse(set(workflow.get("permissions", {}).values()) - {"read"})
            for name, job in workflow["jobs"].items():
                if (path.name, name) == ("badges.yml", "publish"):
                    self.assertEqual(job["permissions"], {"contents": "write", "actions": "read"})
                else:
                    self.assertFalse(set(job.get("permissions", {}).values()) - {"read"})

    def test_jobs_have_only_the_required_access_and_no_privileged_trigger(self):
        for path in sorted(WORKFLOWS.glob("*.y*ml")):
            workflow = load(path)
            with self.subTest(file=path.name):
                self.assertFalse({"pull_request_target", "workflow_run"} & set(workflow["on"]))
            for name, job in workflow["jobs"].items():
                with self.subTest(file=path.name, job=name):
                    permissions = job.get("permissions", workflow.get("permissions"))
                    self.assertIsInstance(permissions, dict, "Expected explicit permissions for each job")
                    if (path.name, name) == ("badges.yml", "publish"):
                        continue
                    self.assertEqual(set(permissions.values()) - {"read"}, set())
                    self.assertNotIn("actions", workflow.get("permissions") or {})
                    if name == "previous" or (path.name, name) == ("badges.yml", "calculate"):
                        self.assertEqual(job.get("permissions"), {"actions": "read", "contents": "read"})
                    else:
                        self.assertNotIn("actions", permissions)


def npm_folders():
    """Gives the folders of the package.json files of the repository, as Dependabot directories."""
    folders = set()
    for folder, subfolders, files in os.walk(ROOT):
        subfolders[:] = [name for name in subfolders if not name.startswith(".") and name not in SKIPPED_FOLDERS]
        if "package.json" in files:
            folders.add("/" + Path(folder).relative_to(ROOT).as_posix().removeprefix("."))
    return folders


class Dependabot(TestCase):
    def setUp(self):
        self.assertTrue(DEPENDABOT.is_file(), "Missing .github/dependabot.yml")
        self.configuration = load(DEPENDABOT)
        self.updates = self.configuration["updates"]

    def entries(self):
        for update in self.updates:
            self.assertIn("directory", update, "Expected one directory for each entry")
            yield (update["package-ecosystem"], update["directory"]), update

    def test_has_one_entry_for_each_ecosystem_and_folder(self):
        self.assertEqual(self.configuration["version"], "2")
        self.assertEqual(sorted(key for key, _ in self.entries()), sorted(DEPENDABOT_UPDATES))

    def test_updates_each_npm_manifest_of_the_repository(self):
        folders = {folder for (ecosystem, folder), _ in self.entries() if ecosystem == "npm"}
        self.assertEqual(folders, npm_folders())

    def test_checks_each_entry_weekly_after_the_cooldown_in_one_group(self):
        groups = {("composer", "/"): "composer", ("composer", "/release"): "release",
                  ("github-actions", "/"): "github-actions", ("npm", "/site"): "site",
                  ("npm", "/tests/Conformance"): "conformance-suite", ("npm", "/scripts/badges"): "badges"}
        for key, update in self.entries():
            with self.subTest(entry=key):
                self.assertEqual(update["groups"], {groups[key]: {"patterns": ["*"]}})
                self.assertEqual(update["schedule"], {"interval": "weekly"})
                self.assertEqual(update["cooldown"], {"default-days": "7"})

    def test_gives_each_entry_its_versioning_strategy(self):
        for key, update in self.entries():
            with self.subTest(entry=key):
                self.assertEqual(update.get("versioning-strategy"), DEPENDABOT_UPDATES.get(key))

    def test_tracks_transitive_packages_in_the_release_lock(self):
        release = dict(self.entries())[("composer", "/release")]
        self.assertEqual(release["allow"], [{"dependency-type": "all"}])

    def test_npm_manifests_pin_exact_versions(self):
        for folder in sorted(npm_folders()):
            manifest = json.loads((ROOT / folder.lstrip("/") / "package.json").read_text(encoding="utf-8"))
            for section in ("dependencies", "devDependencies", "optionalDependencies", "peerDependencies"):
                for name, version in manifest.get(section, {}).items():
                    with self.subTest(folder=folder, package=name):
                        self.assertRegex(version, EXACT_VERSION)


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
                write_fixtures(folder, {name: content})
                result = zizmor(folder)
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
                for audit in audits:
                    self.assertIn(f"[{audit}]", result.stdout)

    def test_fails_on_an_unreadable_file_next_to_a_valid_workflow(self):
        with tempfile.TemporaryDirectory() as folder:
            write_fixtures(folder, {"workflows/valid.yml": VALID_WORKFLOW})
            result = zizmor(folder)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            write_fixtures(folder, {"dependabot.yml": UNREADABLE_DEPENDABOT})
            result = zizmor(folder)
            self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)


class LatestSuiteInstall(TestCase):
    def setUp(self):
        steps = load(CONFORMANCE)["jobs"]["conformance"]["steps"]
        self.step = next(step for step in steps if step.get("if") == "env.SUITE_TRACK == 'latest' && env.CACHE_ONLY != 'true'")

    def test_workflows_have_no_zizmor_suppressions(self):
        for path in sorted((ROOT / ".github").rglob("*.y*ml")):
            with self.subTest(file=path.name):
                self.assertNotRegex(path.read_text(encoding="utf-8"), r"#\s*zizmor:")
        for name in ZIZMOR_CONFIGURATIONS:
            with self.subTest(configuration=name):
                self.assertFalse((ROOT / name).exists())
        self.assertNotIn("config", zizmor_action()["with"])

    def test_locks_the_selected_release_then_installs_from_the_lock(self):
        self.assertEqual(self.step["env"], {"SUITE_VERSION": "${{ needs.latest.outputs.version }}"})
        command = self.step["run"]
        manifest = command.find('> "$folder/package.json"')
        lock = command.find("npm install --package-lock-only --ignore-scripts")
        install = command.find("npm ci --ignore-scripts")
        self.assertGreaterEqual(manifest, 0)
        self.assertLess(manifest, lock)
        self.assertLess(lock, install)
        self.assertIn('"@modelcontextprotocol/conformance": process.env.SUITE_VERSION', command)

    def test_an_adhoc_install_still_fails_the_audit(self):
        with tempfile.TemporaryDirectory() as folder:
            shutil.copytree(ROOT / ".github", Path(folder) / ".github")
            write_fixtures(folder, {"workflows/adhoc.yml": ADHOC_WORKFLOW})
            result = zizmor(folder)
            self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertIn("[adhoc-packages]", result.stdout)
            self.assertIn("workflows/adhoc.yml", result.stdout)


if __name__ == "__main__":
    main()
