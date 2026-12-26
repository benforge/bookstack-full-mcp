"""Check the artifacts and caches of the workflows, and the check of the Composer cache.

The repository is public, so the artifacts and caches of its runs are public too.
No workflow keeps an artifact. The only cache is the Composer cache of package
archives: each Composer job restores it, and only main saves it.
"""

import copy
import itertools
import os
import re
import subprocess
import tempfile
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / ".github/workflows"
CHECK_SCRIPT = ROOT / "scripts/check-composer-cache.sh"
GUIDE = ROOT / "docs/release-zip.md"

SETUP_PHP_SOURCE = ("https://github.com/shivammathur/setup-php/blob/c91f2a269170e088f7ac26baf75b2ed61772ce8a"
                    "/README.md#cache-composer-dependencies")
GITHUB_SOURCE = "https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching"
SAVE_SOURCE = "https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/saveImpl.ts"
CACHE_FOLDER = "~/.cache/composer"
FILES_OUTPUT = "${{ steps.composer-cache.outputs.dir }}"
PRIMARY_KEY = "${{ steps.composer-restore.outputs.cache-primary-key }}"
SAVE_CONDITION = "github.ref == 'refs/heads/main' && github.event_name != 'pull_request'"
CHECK_COMMAND = 'scripts/check-composer-cache.sh "$COMPOSER_CACHE_FILES"'
CACHE_ACTIONS = ("actions/cache/restore", "actions/cache/save")
REFUSED_ACTIONS = ("actions/upload-artifact", "actions/download-artifact", "actions/cache")
BOOKSTACK_FETCH = re.compile(r"github\.com/BookStackApp/BookStack\.git ([0-9a-f]{40})")
# A command of a step that can run Composer.
COMPOSER_COMMAND = re.compile(r"\bcomposer\b(?!\.lock)|\.(?:sh|php)\b")
PIN = re.compile(r"^\s*(?:-\s+)?uses:\s*(actions/cache/(?:restore|save)@[0-9a-f]{40})\s*#\s*(v\d+\.\d+\.\d+)\s*$", re.M)

RULE = ("CI keeps no artifact. It keeps one type of cache only: the Composer archives of public packages, "
        "written from `main` only. GitHub deletes a cache entry after 7 days without access.")


def load(text):
    return yaml.load(text, Loader=yaml.BaseLoader)


def workflows():
    return {path.name: load(path.read_text(encoding="utf-8")) for path in sorted(WORKFLOWS.glob("*.yml"))}


def action(step):
    return step.get("uses", "").split("@")[0]


def is_composer_job(job):
    return any(action(step) == "shivammathur/setup-php" or COMPOSER_COMMAND.search(step.get("run", ""))
               for step in job["steps"])


def expected_prefix(workflow_name, key, job):
    """The restore key: the runner OS, the workflow, the job and each matrix value."""
    matrix = job.get("strategy", {}).get("matrix", {})
    values = "".join(f"${{{{ matrix.{variable} }}}}-" for variable in matrix)
    return f"${{{{ runner.os }}}}-composer-{workflow_name.removesuffix('.yml')}-{key}-{values}"


def expected_key(workflow_name, key, job):
    """The primary key: the restore key, the pinned BookStack commit and the hash of composer.lock."""
    commands = "\n".join(step.get("run", "") for step in job["steps"])
    bookstack = "".join(f"bookstack-{sha}-" for sha in sorted(set(BOOKSTACK_FETCH.findall(commands))))
    checkout = job["steps"][0].get("with", {}).get("path", ".")
    lock = "composer.lock" if checkout == "." else f"{checkout}/composer.lock"
    return f"{expected_prefix(workflow_name, key, job)}{bookstack}${{{{ hashFiles('{lock}') }}}}"


def step_problems(where, step):
    """Refuses artifacts, a one-step cache and a cache that is part of another action."""
    name, inputs = action(step), step.get("with", {})
    problems = []
    if name in REFUSED_ACTIONS or (name.startswith("actions/cache/") and name not in CACHE_ACTIONS):
        problems.append(f"{where}: refused action {name}")
    for item, value in inputs.items():
        if "cache" in item and not (name == "actions/setup-node" and item == "package-manager-cache"):
            problems.append(f"{where}: refused cache input {item} of {name}")
    if name == "actions/setup-node" and inputs.get("package-manager-cache") != "false":
        problems.append(f"{where}: expected setup-node with package-manager-cache: false")
    if "continue-on-error" in step:
        problems.append(f"{where}: expected each step to fail the job")
    return problems


def composer_job_problems(where, workflow_name, key, job):
    """Checks the restore, the content check and the save of a Composer job."""
    steps = job["steps"]
    problems = []
    if job.get("env", {}).get("COMPOSER_CACHE_DIR") != CACHE_FOLDER:
        problems.append(f"{where}: expected COMPOSER_CACHE_DIR: {CACHE_FOLDER} in the job env")
    located = [i for i, step in enumerate(steps) if step.get("id") == "composer-cache"]
    restores = [i for i, step in enumerate(steps) if action(step) == "actions/cache/restore"]
    checks = [i for i, step in enumerate(steps) if step.get("run", "").strip() == CHECK_COMMAND]
    saves = [i for i, step in enumerate(steps) if action(step) == "actions/cache/save"]
    if len(located) != 1 or len(restores) != 1 or len(checks) != 1 or len(saves) != 1:
        return problems + [f"{where}: expected one locate, one restore, one check and one save step of the Composer cache"]
    locate, restore, check, save = steps[located[0]], steps[restores[0]], steps[checks[0]], steps[saves[0]]

    first = [action(step) for step in steps[:restores[0]]]
    if first != ["actions/checkout", "shivammathur/setup-php", ""] or located[0] != restores[0] - 1:
        problems.append(f"{where}: expected the restore before the first Composer command, "
                        f"after the checkout, setup-php and the locate step")
    if not re.fullmatch(r'dir=\$\(composer config cache-files-dir\)\necho "dir=\$dir" >> "\$GITHUB_OUTPUT"\n?',
                        locate.get("run", "")):
        problems.append(f"{where}: expected the locate step to give the output of composer config cache-files-dir")

    restore_inputs = restore.get("with", {})
    prefix, primary = expected_prefix(workflow_name, key, job), expected_key(workflow_name, key, job)
    if restore.get("id") != "composer-restore" or "if" in restore or set(restore_inputs) != {"path", "key", "restore-keys"}:
        problems.append(f"{where}: expected the restore step composer-restore with path, key and restore-keys only")
    if restore_inputs.get("path") != FILES_OUTPUT:
        problems.append(f"{where}: expected the restore of {FILES_OUTPUT} only, got {restore_inputs.get('path')}")
    if restore_inputs.get("key") != primary:
        problems.append(f"{where}: expected the key {primary}, got {restore_inputs.get('key')}")
    if restore_inputs.get("restore-keys") != prefix:
        problems.append(f"{where}: expected the restore key {prefix}, got {restore_inputs.get('restore-keys')}")

    checkout = steps[0].get("with", {}).get("path", ".")
    if "if" in check or check.get("env") != {"COMPOSER_CACHE_FILES": FILES_OUTPUT} \
            or check.get("working-directory", ".") != checkout:
        problems.append(f"{where}: expected the content check of {FILES_OUTPUT} from the checkout, on each branch")
    if saves[0] != checks[0] + 1:
        problems.append(f"{where}: expected the content check just before the save")
    later = [step for step in steps[checks[0] + 1:] if step is not save]
    if any("uses" in step or COMPOSER_COMMAND.search(step.get("run", "")) for step in later):
        problems.append(f"{where}: expected no Composer command after the content check")

    if save.get("if") != SAVE_CONDITION:
        problems.append(f"{where}: expected the save on main outside pull_request only: if: {SAVE_CONDITION}")
    if save.get("with") != {"path": FILES_OUTPUT, "key": PRIMARY_KEY}:
        problems.append(f"{where}: expected the save of {FILES_OUTPUT} with the key {PRIMARY_KEY}")
    return problems


def cache_problems(checked):
    """Gives the broken artifact and cache rules of the workflows."""
    problems = []
    for workflow_name, workflow in checked.items():
        for key, job in workflow["jobs"].items():
            where = f"{workflow_name} {key}"
            for step in job["steps"]:
                problems += step_problems(where, step)
            if "continue-on-error" in job:
                problems.append(f"{where}: expected a failed step to fail the job")
            if is_composer_job(job):
                problems += composer_job_problems(where, workflow_name, key, job)
            elif any(action(step) in CACHE_ACTIONS for step in job["steps"]):
                problems.append(f"{where}: expected no cache in a job without Composer")
    return problems


def composer_jobs(checked):
    return [(name, key, job) for name, workflow in checked.items()
            for key, job in workflow["jobs"].items() if is_composer_job(job)]


class Workflows(TestCase):
    def test_follow_the_artifact_and_cache_rules(self):
        self.assertEqual(cache_problems(workflows()), [])

    def test_restore_a_cache_in_each_job_that_runs_composer(self):
        names = {(name, key) for name, key, _ in composer_jobs(workflows())}
        self.assertEqual(names, {("bookstack.yml", "host"), ("composer.yml", "check"),
                                 ("conformance.yml", "conformance")})

    def test_give_each_job_its_own_key(self):
        keys, prefixes = [], []
        for name, key, job in composer_jobs(workflows()):
            primary = expected_key(name, key, job)
            prefix = expected_prefix(name, key, job)
            matrix = job.get("strategy", {}).get("matrix", {})
            for values in itertools.product(*matrix.values()):
                expand = lambda text: re.sub(
                    r"\$\{\{ matrix\.(\w+) \}\}", lambda found: values[list(matrix).index(found[1])], text)
                keys.append(expand(primary).replace("${{ runner.os }}", "Linux"))
                prefixes.append(expand(prefix).replace("${{ runner.os }}", "Linux"))
            with self.subTest(job=key):
                self.assertRegex(primary, r"bookstack-[0-9a-f]{40}-\$\{\{ hashFiles\('[\w./-]*composer\.lock'\) \}\}$")
        self.assertEqual(len(keys), 12)
        self.assertEqual(len(set(keys)), len(keys))
        for prefix in prefixes:
            with self.subTest(prefix=prefix):
                self.assertEqual(sum(key.startswith(prefix) for key in keys), 1)
                self.assertNotIn(",", prefix)
                self.assertLess(len(prefix) + 64, 512)

    def test_pin_the_cache_actions_to_one_release(self):
        pins = set()
        for path in sorted(WORKFLOWS.glob("*.yml")):
            text = path.read_text(encoding="utf-8")
            found = PIN.findall(text)
            uses = re.findall(r"uses:\s*actions/cache\b", text)
            with self.subTest(workflow=path.name):
                self.assertEqual(len(found), len(uses), "Expected a full SHA and a version comment")
            pins |= {(reference.split("@")[1], version) for reference, version in found}
        self.assertEqual(len(pins), 1, pins)

    def test_cite_the_sources_of_the_cache_steps(self):
        for name, _, _ in composer_jobs(workflows()):
            text = (WORKFLOWS / name).read_text(encoding="utf-8")
            with self.subTest(workflow=name):
                for source in (SETUP_PHP_SOURCE, GITHUB_SOURCE, SAVE_SOURCE):
                    self.assertIn(source, text)


def mutated(change):
    checked = copy.deepcopy(workflows())
    change(checked)
    return cache_problems(checked)


def steps_of(checked, workflow="composer.yml", job="check"):
    return checked[workflow]["jobs"][job]["steps"]


def find(steps, prefix):
    return next(step for step in steps if action(step) == prefix or step.get("id") == prefix)


def drop(steps, prefix):
    steps.remove(find(steps, prefix))


class Guard(TestCase):
    def assertRefused(self, change, message):
        problems = mutated(change)
        self.assertTrue(any(message in problem for problem in problems), problems)

    def test_refuses_artifacts_and_a_one_step_cache(self):
        for name in REFUSED_ACTIONS + ("actions/cache/other",):
            with self.subTest(action=name):
                self.assertRefused(lambda checked: steps_of(checked).append({"uses": f"{name}@{'0' * 40}"}),
                                   f"refused action {name}")

    def test_refuses_a_cache_that_is_part_of_an_action(self):
        def setup_php_cache(checked):
            find(steps_of(checked), "shivammathur/setup-php")["with"]["cache"] = "true"

        def setup_node_cache(checked):
            node = find(steps_of(checked, "conformance.yml", "conformance"), "actions/setup-node")
            node["with"]["package-manager-cache"] = "true"

        def setup_node_npm(checked):
            find(steps_of(checked, "conformance.yml", "latest"), "actions/setup-node")["with"]["cache"] = "npm"

        self.assertRefused(setup_php_cache, "refused cache input cache of shivammathur/setup-php")
        self.assertRefused(setup_node_cache, "package-manager-cache: false")
        self.assertRefused(setup_node_npm, "refused cache input cache of actions/setup-node")

    def test_refuses_a_save_without_the_main_condition(self):
        for condition in (None, "github.ref == 'refs/heads/main'", "github.event_name != 'pull_request'", "always()"):
            def change(checked):
                save = find(steps_of(checked), "actions/cache/save")
                save.pop("if")
                if condition:
                    save["if"] = condition

            with self.subTest(condition=condition):
                self.assertRefused(change, "expected the save on main outside pull_request only")

    def test_refuses_another_path(self):
        for path in ("vendor", f"{FILES_OUTPUT}\nvendor", "~/.composer", "${{ runner.temp }}"):
            def restore(checked):
                find(steps_of(checked), "actions/cache/restore")["with"]["path"] = path

            def save(checked):
                find(steps_of(checked), "actions/cache/save")["with"]["path"] = path

            with self.subTest(path=path):
                self.assertRefused(restore, f"expected the restore of {FILES_OUTPUT} only")
                self.assertRefused(save, f"expected the save of {FILES_OUTPUT}")

    def test_refuses_a_key_without_the_lock_hash_or_a_matrix_value(self):
        for removed in ("-${{ hashFiles('composer.lock') }}", "${{ matrix.resolution }}-",
                        "bookstack-e3198608d9f6c797ab31fec8b3fa38821ed45f33-", "${{ runner.os }}-"):
            def change(checked):
                restore = find(steps_of(checked), "actions/cache/restore")
                restore["with"]["key"] = restore["with"]["key"].replace(removed, "")

            with self.subTest(removed=removed):
                self.assertRefused(change, "expected the key")

        def other_lock(checked):
            restore = find(steps_of(checked, "bookstack.yml", "host"), "actions/cache/restore")
            restore["with"]["key"] = restore["with"]["key"].replace("bookstack-full-mcp/composer.lock", "**/composer.lock")

        self.assertRefused(other_lock, "expected the key")

    def test_refuses_a_composer_job_without_restore(self):
        for workflow, job in (("composer.yml", "check"), ("bookstack.yml", "host"), ("conformance.yml", "conformance")):
            with self.subTest(workflow=workflow):
                self.assertRefused(lambda checked: drop(steps_of(checked, workflow, job), "actions/cache/restore"),
                                   "expected one locate, one restore, one check and one save")

    def test_refuses_a_restore_after_the_first_composer_command(self):
        def change(checked):
            steps = steps_of(checked)
            restore = find(steps, "actions/cache/restore")
            steps.remove(restore)
            steps.insert(len(steps) - 2, restore)

        self.assertRefused(change, "expected the restore before the first Composer command")

    def test_refuses_a_missing_or_late_content_check(self):
        def late(checked):
            steps = steps_of(checked)
            check = next(step for step in steps if step.get("run", "").strip() == CHECK_COMMAND)
            steps.remove(check)
            steps.append(check)

        def conditional(checked):
            next(step for step in steps_of(checked) if step.get("run", "").strip() == CHECK_COMMAND)["if"] = SAVE_CONDITION

        def composer_after(checked):
            steps_of(checked).insert(-1, {"run": "composer update"})

        self.assertRefused(late, "expected the content check just before the save")
        self.assertRefused(conditional, "on each branch")
        self.assertRefused(composer_after, "expected no Composer command after the content check")

    def test_refuses_a_tolerated_failure(self):
        self.assertRefused(lambda checked: find(steps_of(checked), "actions/cache/save").update({"continue-on-error": "true"}),
                           "expected each step to fail the job")

    def test_refuses_a_cache_in_a_job_without_composer(self):
        def change(checked):
            restore = find(steps_of(checked), "actions/cache/restore")
            steps_of(checked, "conformance.yml", "latest").append(copy.deepcopy(restore))

        self.assertRefused(change, "expected no cache in a job without Composer")


class ContentCheck(TestCase):
    """Runs scripts/check-composer-cache.sh with a stub composer on a fixture runner."""

    def setUp(self):
        self.addCleanup(self.cleanup)
        self.work = Path(tempfile.mkdtemp())
        self.workspace = self.work / "workspace"
        self.runner_temp = self.work / "runner-temp"
        self.home = self.work / "home/.composer"
        self.files = self.work / "home/.cache/composer/files"
        for folder in (self.workspace, self.runner_temp, self.home, self.files, self.work / "bin"):
            folder.mkdir(parents=True)
        (self.home / "auth.json").write_text('{"github-oauth": {"github.com": "fixture"}}', encoding="utf-8")
        stub = self.work / "bin/composer"
        stub.write_text('#!/usr/bin/env bash\ncase "$*" in\n'
                        '  "config home") echo "$STUB_HOME" ;;\n'
                        '  "config cache-files-dir") echo "$STUB_FILES" ;;\n'
                        '  *) echo "unexpected composer $*" >&2; exit 9 ;;\nesac\n', encoding="utf-8")
        stub.chmod(0o755)
        self.archive("laravel/framework")
        self.archive("phpstan/phpstan")

    def cleanup(self):
        subprocess.run(["chmod", "-R", "u+rwx", str(self.work)], check=False)
        subprocess.run(["rm", "-rf", "--", str(self.work)], check=True)

    def archive(self, package, name="0123456789abcdef0123456789abcdef01234567.zip", content=b"PK\x03\x04fixture"):
        path = self.files / package / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content)
        return path

    def run_check(self, folder=None, files=None, home=None):
        folder = str(folder or self.files)
        env = {
            "PATH": f"{self.work / 'bin'}{os.pathsep}{os.environ['PATH']}",
            "GITHUB_WORKSPACE": str(self.workspace),
            "RUNNER_TEMP": str(self.runner_temp),
            "STUB_HOME": str(home or self.home),
            "STUB_FILES": str(files or folder),
        }
        return subprocess.run([str(CHECK_SCRIPT), folder], cwd=ROOT, env=env,
                              capture_output=True, text=True, check=False)

    def assertRefused(self, message, **arguments):
        result = self.run_check(**arguments)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn(message, result.stderr)

    def test_accepts_package_archives(self):
        result = self.run_check()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("2 package archives", result.stdout)

    def test_accepts_an_empty_folder(self):
        subprocess.run(["rm", "-rf", "--", str(self.files)], check=True)
        self.files.mkdir()
        self.assertEqual(self.run_check().returncode, 0)

    def test_refuses_a_composer_configuration(self):
        for name in ("auth.json", "config.json"):
            with self.subTest(name=name):
                path = self.files / name
                path.write_text("{}", encoding="utf-8")
                self.assertRefused(f"{name} is a Composer configuration file")
                path.unlink()
        self.archive("vendor/package", "auth.json")
        self.assertRefused("vendor/package/auth.json is a Composer configuration file")

    def test_refuses_a_module_zip(self):
        self.archive("release", "bookstack-full-mcp-v0.2.0-fixture.zip")
        self.assertRefused("is a module ZIP")

    def test_refuses_a_file_of_the_repository(self):
        self.archive("vendor/package", content=(ROOT / "composer.json").read_bytes())
        self.assertRefused("is a file of the repository")

    def test_refuses_any_other_file(self):
        for package, name, content in (
                ("composer", "autoload.php", b"<?php"),
                ("vendor/package", "0123456789abcdef0123456789abcdef01234567.tar", b"PK\x03\x04"),
                ("vendor/package", "0123456789abcdef0123456789abcdef0123456.zip", b"PK\x03\x04"),
                ("vendor/package/src", "0123456789abcdef0123456789abcdef01234567.zip", b"PK\x03\x04"),
                ("", ".htaccess", b"Deny from all"),
        ):
            with self.subTest(name=f"{package}/{name}"):
                path = self.files / package / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(content)
                self.assertRefused("is not a package archive of Composer")
                path.unlink()

    def test_refuses_an_archive_that_is_not_a_zip(self):
        self.archive("vendor/package", content=b"not a zip")
        self.assertRefused("is not a ZIP archive")

    def test_refuses_a_link(self):
        (self.files / "vendor").mkdir()
        (self.files / "vendor/package").symlink_to(self.home)
        self.assertRefused("vendor/package is not a regular file or folder")

    def test_refuses_another_folder_than_cache_files_dir(self):
        other = self.work / "other"
        other.mkdir()
        self.assertRefused("is not the cache-files-dir of Composer", folder=other, files=self.files)

    def test_refuses_a_missing_folder(self):
        self.assertRefused("is not a folder", folder=self.work / "missing")

    def test_refuses_a_folder_in_the_composer_home_the_checkout_or_the_runner_temp_folder(self):
        for base in (self.home, self.workspace / "bookstack-full-mcp", self.runner_temp):
            folder = base / "cache/files"
            folder.mkdir(parents=True, exist_ok=True)
            self.addCleanup(subprocess.run, ["rm", "-rf", "--", str(base / "cache")], check=True)
            with self.subTest(base=base):
                self.assertRefused(f"{folder} is in ", folder=folder)

    def test_refuses_the_composer_home(self):
        self.assertRefused(f"{self.home} is in ", folder=self.home, home=self.home)


class Documentation(TestCase):
    def setUp(self):
        self.text = " ".join(GUIDE.read_text(encoding="utf-8").split())

    def test_gives_the_exact_rule(self):
        self.assertNotIn("CI keeps no artifact and no cache", self.text)
        self.assertIn(" ".join(RULE.split()), self.text)

    def test_cites_the_sources(self):
        for source in (SETUP_PHP_SOURCE, GITHUB_SOURCE, SAVE_SOURCE):
            with self.subTest(source=source):
                self.assertIn(source, self.text)
        self.assertIn("Cache Composer Dependencies", self.text)
        self.assertIn("Dependency caching reference", self.text)

    def test_checks_the_artifacts_and_the_caches_of_the_first_run(self):
        self.assertIn('gh api "repos/{owner}/{repo}/actions/runs/$run/artifacts" --jq .total_count', self.text)
        self.assertIn("gh api --paginate \"repos/{owner}/{repo}/actions/caches\" "
                      "--jq '.actions_caches[] | [.ref, .key] | @tsv'", self.text)
        self.assertIn("Each cache has the ref `refs/heads/main` and a key that starts with `Linux-composer-`",
                      self.text)


if __name__ == "__main__":
    main()
