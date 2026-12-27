"""Check the artifacts and caches of the workflows, and the check of the Composer cache.

The repository is public, so the artifacts and caches of its runs are public too.
No workflow keeps an artifact. The only cache is the Composer cache of package
archives: each Composer job restores it, and only main saves it.
"""

import copy
import hashlib
import itertools
import os
import re
import shutil
import subprocess
import tempfile
import zipfile
from collections import Counter
from pathlib import Path
from unittest import TestCase, main
from unittest.mock import patch

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / ".github/workflows"
CHECK_SCRIPT = ROOT / "scripts/check-composer-cache.sh"
GUIDE = ROOT / "docs/release-zip.md"

SETUP_PHP_SOURCE = ("https://github.com/shivammathur/setup-php/blob/c91f2a269170e088f7ac26baf75b2ed61772ce8a"
                    "/README.md#cache-composer-dependencies")
GITHUB_SOURCE = "https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching"
SAVE_SOURCE = "https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/src/saveImpl.ts"
# saveImpl logs "Cache saved with key: <primary key>" only when saveCache gives a cache ID, so not for an existing key.
SAVED_LINE_SOURCE = f"{SAVE_SOURCE}#L65-L74"
# restoreImpl logs "Cache restored from key: <key of the restored cache>" after a restore.
RESTORED_LINE_SOURCE = ("https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9"
                        "/src/restoreImpl.ts#L80-L84")
# GitHub ignores case when it compares strings in an expression.
EXPRESSIONS_SOURCE = "https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#operators"
# [[ string == "pattern" ]] matches a quoted pattern as a string, with case unless nocasematch is set.
BASH_SOURCE = "https://manpages.ubuntu.com/manpages/noble/en/man1/bash.1.html"
# unzip -t extracts each file in memory and compares its CRC. Its exit code is 0 only without error or warning.
UNZIP_SOURCE = "https://manpages.ubuntu.com/manpages/noble/en/man1/unzip.1.html"
CACHE_FOLDER = "~/.cache/composer"
FILES_OUTPUT = "${{ steps.composer-cache.outputs.dir }}"
PRIMARY_KEY = "${{ steps.composer-restore.outputs.cache-primary-key }}"
CACHE_WORK = "env.CACHE_ONLY != 'true' || steps.composer-restore.outputs.cache-hit != 'true'"
LOOKUP_ONLY = "${{ env.CACHE_ONLY == 'true' }}"
SAVE_CONDITION = ("steps.main-ref.outputs.exact == 'true' && github.event_name != 'pull_request' && "
                  f"({CACHE_WORK})")
REF_STEP = {
    "name": "Compare the ref with main, with case",
    "id": "main-ref",
    "if": CACHE_WORK,
    "run": 'shopt -u nocasematch\nif [[ "$GITHUB_REF" == "refs/heads/main" ]]; then\n'
           '  echo "exact=true" >> "$GITHUB_OUTPUT"\nfi\n',
}
CHECK_COMMAND = 'scripts/check-composer-cache.sh "$COMPOSER_CACHE_FILES"'
# Just after the restore, this step writes the path and the SHA-256 of each restored file to the runner temp folder.
LIST_COMMAND = 'scripts/check-composer-cache.sh --list "$COMPOSER_CACHE_FILES"'
RESTORED_LIST = "composer-cache-restored.sha256"
CACHE_ACTIONS = ("actions/cache/restore", "actions/cache/save")
# The closed list of the actions of the workflows, each with the source of its cache behaviour.
# The guard refuses any other action, for example actions/setup-go, which caches by default:
# https://github.com/actions/setup-go#caching-dependency-files-and-build-outputs
ALLOWED_ACTIONS = (
    # No cache input, and no cache step. The inputs of
    # https://github.com/actions/checkout/blob/3d3c42e5aac5ba805825da76410c181273ba90b1/action.yml
    "actions/checkout",
    # No cache input. The README tells to cache with actions/cache, section Cache Composer Dependencies:
    # https://github.com/shivammathur/setup-php/blob/c91f2a269170e088f7ac26baf75b2ed61772ce8a/action.yml
    "shivammathur/setup-php",
    # Caches npm by default when package.json gives npm as its package manager.
    # package-manager-cache: false stops it. The inputs cache and package-manager-cache of
    # https://github.com/actions/setup-node/blob/8fccf151e3ba8038c300f83b40c8fd1e94f9c5ce/action.yml
    "actions/setup-node",
    # Runs zizmor, with no cache step. The steps of
    # https://github.com/zizmorcore/zizmor-action/blob/1b4550e929643b8b26a62303c6bd64814271a4f1/action.yml
    "zizmorcore/zizmor-action",
    # The restore and the save of the Composer cache:
    # https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/restore/action.yml
    # https://github.com/actions/cache/blob/55cc8345863c7cc4c66a329aec7e433d2d1c52a9/save/action.yml
    "actions/cache/restore",
    "actions/cache/save",
)
REFUSED_ACTIONS = ("actions/upload-artifact", "actions/download-artifact", "actions/cache")
BOOKSTACK_FETCH = re.compile(r"github\.com/BookStackApp/BookStack\.git ([0-9a-f]{40})")
# A command of a step that can run Composer.
COMPOSER_COMMAND = re.compile(r"\bcomposer\b(?!\.lock)|\.(?:sh|php)\b")
PIN = re.compile(r"^\s*(?:-\s+)?uses:\s*(actions/cache/(?:restore|save)@[0-9a-f]{40})\s*#\s*(v\d+\.\d+\.\d+)\s*$", re.M)

RULE = ("CI keeps no artifact. It keeps one type of cache only: the Composer archives of public packages. "
        "GitHub deletes a cache entry after 7 days without access.")
# The search order of the restore: the primary key, then the restore key, in the current branch, then in the
# default branch.
KEY_MATCHING_SOURCE = f"{GITHUB_SOURCE}#cache-key-matching"
# hashFiles gives the SHA-256 of the SHA-256 digests of the files, in the runner v2.339.1.
HASHFILES_SOURCE = ("https://github.com/actions/runner/blob/2c08e0f25a4a47d58d3b7a04f70bb13cd84861e6"
                    "/src/Misc/expressionFunc/hashFiles/src/hashFiles.ts")
HASHFILES_DOCUMENTATION = "https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#hashfiles"
# gh auth status exits with 1 when an account has an authentication problem.
GH_AUTH_STATUS_SOURCE = "https://cli.github.com/manual/gh_auth_status"
# gh replaces {owner} and {repo} with the repository of the current folder.
GH_API_SOURCE = "https://cli.github.com/manual/gh_api"
# The access that the block needs: read access to the run logs, and the Actions read permission for the caches.
LOGS_ACCESS_SOURCE = "https://docs.github.com/en/rest/actions/workflow-runs#download-workflow-run-logs"
CACHES_ACCESS_SOURCE = "https://docs.github.com/en/rest/actions/cache#list-github-actions-caches-for-a-repository"
# A step without a status check function gets success(): it runs only if all the steps before it passed.
STATUS_CHECK_SOURCE = ("https://docs.github.com/en/actions/reference/workflows-and-actions/expressions"
                       "#status-check-functions")
# set_composer_auth_helper and update_auth_json write auth.json with the token in $HOME/.composer.
AUTH_JSON_SOURCE = ("https://github.com/shivammathur/setup-php/blob/c91f2a269170e088f7ac26baf75b2ed61772ce8a"
                    "/src/scripts/tools/add_tools.sh")
# Anyone who can open a pull request can read the caches of the base branch, and caches are not signed or verified.
BEST_PRACTICES_SOURCE = f"{GITHUB_SOURCE}#best-practices-for-using-caches-securely"
RESTRICTIONS_SOURCE = f"{GITHUB_SOURCE}#restrictions-for-accessing-a-cache"
# GitHub deletes a cache entry after 7 days without access, and the oldest caches above the size limit.
EVICTION_SOURCE = f"{GITHUB_SOURCE}#usage-limits-and-eviction-policy"
# The comment of COMPOSER_CACHE_DIR in each workflow.
CACHE_DIR_COMMENT = ("A fixed folder out of the Composer home. setup-php writes auth.json with the token in the "
                     "Composer home, functions set_composer_auth_helper and update_auth_json of " + AUTH_JSON_SOURCE)
# The comment of the save step of each workflow.
SAVE_COMMENT = (
    "A job that fails does not save. The save step has no status check function, so it runs only if all the "
    "steps before it passed, section Status check functions of " + STATUS_CHECK_SOURCE + " actions/cache/save "
    "logs an existing key or a failure of the cache service as a message, and the step passes: " + SAVE_SOURCE)
# The one rule of the content check, in the comment of the check step of each workflow.
CHECK_COMMENT = (
    "The check accepts a package archive if a Composer install of the job installed its <vendor>/<package>, "
    "or if the list of the restored files has its path and its SHA-256. In the two cases, the archive must be "
    "a ZIP that unzip -t accepts, and the check refuses a module ZIP and any other file. unzip -t extracts "
    "each file in memory and compares its CRC, sections OPTIONS and DIAGNOSTICS of "
    "https://manpages.ubuntu.com/manpages/noble/en/man1/unzip.1.html")
# The comment of the list step of each workflow.
LIST_COMMENT = (
    "The restore tries the primary key, then the restore key. It searches the current branch, then main. "
    "A pull request can also restore the caches of its base branch. Sections Cache key matching and "
    "Restrictions for accessing a cache of "
    "https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching "
    "The check accepts a package archive if one of two conditions is true: a Composer install of the job "
    "installed its package, or the list that this step writes has its path and its SHA-256.")
# The comment of the first cache step of each workflow.
LOCATE_COMMENT = (
    "Cache Composer Dependencies, README of setup-php: " + SETUP_PHP_SOURCE + " Dependency caching reference, "
    "section Best practices for using caches securely: anyone who can open a pull request can read the caches of "
    "the base branch, and GitHub does not sign or verify them. Each job restores the archives of public packages, "
    "and only main saves them. " + BEST_PRACTICES_SOURCE)
FIRST_RUN = "### Check the first run after a change of the workflow"
# A mutation job installs the packages of the harness job of its resolution. It restores the cache of this job,
# with the same key, and does not save it.
CACHE_READERS = {("composer.yml", "mutation"): "check"}
# The manifest check of the mutation batches writes the class autoloader only: it installs no package and keeps
# no cache. The jobs that look for a previous run also install no package.
NO_PACKAGE_JOBS = {("composer.yml", "batches"): ["composer dump-autoload --dev --no-interaction",
                                                 "scripts/ci-mutation.sh"],
                   **{(name, "previous"): ["bash scripts/ci-previous-success.sh"]
                      for name in ("composer.yml", "bookstack.yml", "conformance.yml", "zizmor.yml")}}


def load(text):
    return yaml.load(text, Loader=yaml.BaseLoader)


def workflow_paths():
    """GitHub reads a workflow file with the .yml or the .yaml extension, section About YAML syntax for workflows:
    https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#about-yaml-syntax-for-workflows
    """
    return sorted(path for pattern in ("*.yml", "*.yaml") for path in WORKFLOWS.glob(pattern))


def workflows():
    return {path.name: load(path.read_text(encoding="utf-8")) for path in workflow_paths()}


def action(step):
    return step.get("uses", "").split("@")[0]


def is_composer_job(job):
    return any(action(step) == "shivammathur/setup-php" or COMPOSER_COMMAND.search(step.get("run", ""))
               for step in job["steps"])


def expected_prefix(workflow_name, key, job):
    """The restore key: the runner OS, the workflow, the job and each matrix value."""
    matrix = job.get("strategy", {}).get("matrix", {})
    values = "".join(f"${{{{ matrix.{variable} }}}}-" for variable in matrix)
    return f"${{{{ runner.os }}}}-composer-{Path(workflow_name).stem}-{key}-{values}"


def expected_key(workflow_name, key, job):
    """The primary key: the restore key, the pinned BookStack commit and the hash of composer.lock."""
    commands = "\n".join(step.get("run", "") for step in job["steps"])
    bookstack = "".join(f"bookstack-{sha}-" for sha in sorted(set(BOOKSTACK_FETCH.findall(commands))))
    checkout = job["steps"][0].get("with", {}).get("path", ".")
    lock = "composer.lock" if checkout == "." else f"{checkout}/composer.lock"
    return f"{expected_prefix(workflow_name, key, job)}{bookstack}${{{{ hashFiles('{lock}') }}}}"


def step_problems(where, step):
    """Refuses an action out of the closed list, and a cache that is part of an allowed action."""
    name, inputs = action(step), step.get("with", {})
    problems = []
    if "uses" in step and name not in ALLOWED_ACTIONS:
        problems.append(f"{where}: refused action {name}")
    for item, value in inputs.items():
        if "cache" in item and not (name == "actions/setup-node" and item == "package-manager-cache"):
            problems.append(f"{where}: refused cache input {item} of {name}")
    if name == "actions/setup-node" and inputs.get("package-manager-cache") != "false":
        problems.append(f"{where}: expected setup-node with package-manager-cache: false")
    if "continue-on-error" in step:
        problems.append(f"{where}: expected each step to fail the job")
    return problems


def composer_job_problems(where, workflow_name, key, job, key_job):
    """Checks the restore, the content check and the save of a Composer job.

    The key and key_job give the job of the cache: the job itself, or the job whose cache a reader restores.
    """
    steps, reader = job["steps"], key_job is not job
    problems = []
    if job.get("env", {}).get("COMPOSER_CACHE_DIR") != CACHE_FOLDER:
        problems.append(f"{where}: expected COMPOSER_CACHE_DIR: {CACHE_FOLDER} in the job env")
    located = [i for i, step in enumerate(steps) if step.get("id") == "composer-cache"]
    restores = [i for i, step in enumerate(steps) if action(step) == "actions/cache/restore"]
    checks = [i for i, step in enumerate(steps) if step.get("run", "").strip() == CHECK_COMMAND]
    saves = [i for i, step in enumerate(steps) if action(step) == "actions/cache/save"]
    if reader and (len(located) != 1 or len(restores) != 1 or len(checks) != 1 or saves):
        return problems + [f"{where}: expected one locate, one restore, one check and no save step of the Composer cache"]
    if not reader and (len(located) != 1 or len(restores) != 1 or len(checks) != 1 or len(saves) != 1):
        return problems + [f"{where}: expected one locate, one restore, one check and one save step of the Composer cache"]
    locate, restore, check = steps[located[0]], steps[restores[0]], steps[checks[0]]

    first = [action(step) for step in steps[:restores[0]]]
    if first != ["actions/checkout", "shivammathur/setup-php", ""] or located[0] != restores[0] - 1:
        problems.append(f"{where}: expected the restore before the first Composer command, "
                        f"after the checkout, setup-php and the locate step")
    if not re.fullmatch(r'dir=\$\(composer config cache-files-dir\)\necho "dir=\$dir" >> "\$GITHUB_OUTPUT"\n?',
                        locate.get("run", "")):
        problems.append(f"{where}: expected the locate step to give the output of composer config cache-files-dir")

    restore_inputs = restore.get("with", {})
    prefix, primary = expected_prefix(workflow_name, key, key_job), expected_key(workflow_name, key, key_job)
    if restore.get("id") != "composer-restore" or "if" in restore or set(restore_inputs) != {"path", "key", "restore-keys", "lookup-only"}:
        problems.append(f"{where}: expected the restore step composer-restore with path, key, restore-keys and lookup-only")
    if restore_inputs.get("lookup-only") != LOOKUP_ONLY:
        problems.append(f"{where}: expected a lookup without a download only on the cache-only path")
    if restore_inputs.get("path") != FILES_OUTPUT:
        problems.append(f"{where}: expected the restore of {FILES_OUTPUT} only, got {restore_inputs.get('path')}")
    if restore_inputs.get("key") != primary:
        problems.append(f"{where}: expected the key {primary}, got {restore_inputs.get('key')}")
    if restore_inputs.get("restore-keys") != prefix:
        problems.append(f"{where}: expected the restore key {prefix}, got {restore_inputs.get('restore-keys')}")

    checkout = steps[0].get("with", {}).get("path", ".")
    lists = [i for i, step in enumerate(steps) if step.get("run", "").strip() == LIST_COMMAND]
    if lists != [restores[0] + 1]:
        problems.append(f"{where}: expected one list step of the restored files just after the restore, "
                        f"before the first Composer command that installs dependencies")
    else:
        listing = steps[lists[0]]
        if listing.get("if") != CACHE_WORK or listing.get("env") != {"COMPOSER_CACHE_FILES": FILES_OUTPUT} \
                or listing.get("working-directory", ".") != checkout:
            problems.append(f"{where}: expected the list step of {FILES_OUTPUT} from the checkout, on each branch")
    if check.get("if") != CACHE_WORK or check.get("env") != {"COMPOSER_CACHE_FILES": FILES_OUTPUT} \
            or check.get("working-directory", ".") != checkout:
        problems.append(f"{where}: expected the content check of {FILES_OUTPUT} from the checkout, on each branch")
    if reader:
        if any("uses" in step or COMPOSER_COMMAND.search(step.get("run", "")) for step in steps[checks[0] + 1:]):
            problems.append(f"{where}: expected no Composer command after the content check")
        return problems
    save = steps[saves[0]]
    if saves[0] != checks[0] + 2:
        problems.append(f"{where}: expected the content check just before the ref step and the save")
    if steps[checks[0] + 1:checks[0] + 2] != [REF_STEP]:
        problems.append(f"{where}: expected the ref step {REF_STEP} between the content check and the save")
    later = [step for step in steps[checks[0] + 1:] if step is not save]
    if any("uses" in step or COMPOSER_COMMAND.search(step.get("run", "")) for step in later):
        problems.append(f"{where}: expected no Composer command after the content check")

    condition = " ".join(save.get("if", "").split()).removeprefix("${{ ").removesuffix(" }}")
    if condition != SAVE_CONDITION:
        problems.append(f"{where}: expected the save on main outside pull_request only: if: {SAVE_CONDITION}")
    if save.get("with") != {"path": FILES_OUTPUT, "key": PRIMARY_KEY}:
        problems.append(f"{where}: expected the save of {FILES_OUTPUT} with the key {PRIMARY_KEY}")
    return problems


def no_package_problems(where, job, commands):
    """Checks that a job without package runs its commands only, and keeps no cache."""
    problems = []
    if [step["run"].strip() for step in job["steps"] if "run" in step] != commands:
        problems.append(f"{where}: expected the commands {commands} only")
    if re.search(r"\bcomposer\b", (ROOT / "scripts/ci-mutation.sh").read_text(encoding="utf-8")):
        problems.append(f"{where}: expected scripts/ci-mutation.sh to run no Composer command")
    if any(action(step) in CACHE_ACTIONS for step in job["steps"]):
        problems.append(f"{where}: expected no cache in a job without package")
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
            if (workflow_name, key) in NO_PACKAGE_JOBS:
                problems += no_package_problems(where, job, NO_PACKAGE_JOBS[(workflow_name, key)])
            elif is_composer_job(job):
                source = CACHE_READERS.get((workflow_name, key), key)
                problems += composer_job_problems(where, workflow_name, source, job, workflow["jobs"][source])
            elif any(action(step) in CACHE_ACTIONS for step in job["steps"]):
                problems.append(f"{where}: expected no cache in a job without Composer")
    return problems


def composer_jobs(checked):
    return [(name, key, job) for name, workflow in checked.items()
            for key, job in workflow["jobs"].items() if is_composer_job(job) and (name, key) not in NO_PACKAGE_JOBS]


class Workflows(TestCase):
    def test_follow_the_artifact_and_cache_rules(self):
        self.assertEqual(cache_problems(workflows()), [])

    def test_restore_a_cache_in_each_job_that_runs_composer(self):
        names = {(name, key) for name, key, _ in composer_jobs(workflows())}
        self.assertEqual(names, {("bookstack.yml", "host"), ("composer.yml", "check"), ("composer.yml", "mutation"),
                                 ("conformance.yml", "conformance")})

    def test_give_each_job_its_own_key(self):
        keys, prefixes = [], []
        for name, key, job in composer_jobs(workflows()):
            if (name, key) in CACHE_READERS:
                continue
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

    def test_allow_the_actions_that_the_workflows_use_only(self):
        used = {action(step) for workflow in workflows().values() for job in workflow["jobs"].values()
                for step in job["steps"] if "uses" in step}
        self.assertEqual(used, set(ALLOWED_ACTIONS))

    def test_pin_the_cache_actions_to_one_release(self):
        pins = set()
        for path in workflow_paths():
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
                for source in (SETUP_PHP_SOURCE, GITHUB_SOURCE, SAVE_SOURCE, EXPRESSIONS_SOURCE, BASH_SOURCE,
                               UNZIP_SOURCE):
                    self.assertIn(source, text)

    def test_cite_the_source_of_the_zip_check(self):
        self.assertIn(UNZIP_SOURCE, CHECK_SCRIPT.read_text(encoding="utf-8"))

    def test_give_the_restore_order_in_the_header_of_the_check(self):
        lines = CHECK_SCRIPT.read_text(encoding="utf-8").splitlines()[1:]
        header = " ".join(line[1:].strip() for line in itertools.takewhile(lambda line: line.startswith("#"), lines))
        self.assertIn("The restore tries the primary key first, then the most recent cache whose key starts with "
                      "the restore key. It searches the current branch, then main. A pull request can also restore "
                      "the caches of its base branch.", header)
        self.assertNotIn("with the same prefix", header)

    def test_state_the_one_rule_of_the_content_check_and_the_restore_order(self):
        for name, _, _ in composer_jobs(workflows()):
            text = (WORKFLOWS / name).read_text(encoding="utf-8")
            with self.subTest(workflow=name):
                self.assertEqual(step_comment(text, "Check the Composer cache of package archives"), CHECK_COMMENT)
                self.assertEqual(step_comment(text, "List the restored files of the Composer cache"), LIST_COMMENT)
                self.assertNotIn("archive of a package that no Composer install of the job has", text)

    def test_give_the_source_of_the_cache_folder_the_restore_and_the_save(self):
        for name, _, _ in composer_jobs(workflows()):
            text = (WORKFLOWS / name).read_text(encoding="utf-8")
            with self.subTest(workflow=name):
                self.assertEqual(line_comment(text, f"COMPOSER_CACHE_DIR: {CACHE_FOLDER}"), CACHE_DIR_COMMENT)
                self.assertEqual(step_comment(text, "Locate the Composer cache of package archives"), LOCATE_COMMENT)
                self.assertEqual(step_comment(text, "Save the Composer cache from main"), SAVE_COMMENT)


def step_comment(text, step):
    """Gives the comment lines just above the step, joined with spaces.

    A step with an anchor starts with the line "- &anchor", just above its name.
    """
    lines = [line.strip() for line in text.splitlines()]
    for index, line in enumerate(lines[1:], 1):
        if line == f"name: {step}" and re.fullmatch(r"- &[\w-]+", lines[index - 1]):
            return line_comment(text, lines[index - 1])
    return line_comment(text, f"- name: {step}")


def line_comment(text, target):
    """Gives the comment lines just above the first line that is the target, joined with spaces."""
    lines = text.splitlines()
    index = next(i for i, line in enumerate(lines) if line.strip() == target)
    comment = []
    while lines[index - 1].strip().startswith("#"):
        index -= 1
        comment.insert(0, lines[index].strip()[1:].strip())
    return " ".join(comment)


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

    def test_refuses_an_action_out_of_the_closed_list(self):
        for name in ("actions/setup-go", "actions/setup-python", "actions/setup-java", "ruby/setup-ruby"):
            with self.subTest(action=name):
                self.assertRefused(lambda checked: steps_of(checked).append({"uses": f"{name}@{'0' * 40}"}),
                                   f"refused action {name}")
        for reference in ("docker://alpine:3.22", "./.github/actions/local"):
            with self.subTest(action=reference):
                self.assertRefused(lambda checked: steps_of(checked).append({"uses": reference}),
                                   f"refused action {reference}")

    def test_reads_the_workflows_with_the_yaml_extension(self):
        with tempfile.TemporaryDirectory() as folder:
            for path in workflow_paths():
                shutil.copy(path, folder)
            (Path(folder) / "extra.yaml").write_text(
                "on: push\njobs:\n  extra:\n    runs-on: ubuntu-24.04\n    steps:\n"
                f"      - uses: actions/upload-artifact@{'0' * 40}\n", encoding="utf-8")
            with patch(f"{__name__}.WORKFLOWS", Path(folder)):
                problems = cache_problems(workflows())
        self.assertIn("extra.yaml extra: refused action actions/upload-artifact", problems)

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
        for condition in (None, "github.ref == 'refs/heads/main'", "github.event_name != 'pull_request'", "always()",
                          "github.ref == 'refs/heads/main' && github.event_name != 'pull_request'",
                          "steps.main-ref.outputs.exact == 'true'",
                          f"always() && {SAVE_CONDITION}"):
            def change(checked):
                save = find(steps_of(checked), "actions/cache/save")
                save.pop("if")
                if condition:
                    save["if"] = condition

            with self.subTest(condition=condition):
                self.assertRefused(change, "expected the save on main outside pull_request only")

    def test_refuses_a_ref_step_that_ignores_case_or_a_pattern(self):
        for old, new in (("shopt -u nocasematch\n", ""), ("shopt -u", "shopt -s"),
                         ('"refs/heads/main"', "refs/heads/[Mm]ain"), ('"refs/heads/main"', "refs/heads/main*")):
            def change(checked):
                step = find(steps_of(checked), "main-ref")
                step["run"] = step["run"].replace(old, new)

            with self.subTest(new=new):
                self.assertRefused(change, "expected the ref step")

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

    def test_lists_the_restored_files_just_after_the_restore(self):
        for workflow, job in (("composer.yml", "check"), ("bookstack.yml", "host"), ("conformance.yml", "conformance")):
            steps = steps_of(workflows(), workflow, job)
            restore = steps.index(find(steps, "actions/cache/restore"))
            with self.subTest(workflow=workflow):
                self.assertEqual(steps[restore + 1].get("run", "").strip(), LIST_COMMAND)

    def test_refuses_a_missing_late_or_conditional_list_step(self):
        def listing(steps):
            return next(step for step in steps if step.get("run", "").strip() == LIST_COMMAND)

        def missing(checked):
            steps = steps_of(checked)
            steps.remove(listing(steps))

        def late(checked):
            steps = steps_of(checked)
            step = listing(steps)
            steps.remove(step)
            install = next(i for i, other in enumerate(steps) if "composer check" in other.get("run", ""))
            steps.insert(install + 1, step)

        def early(checked):
            steps = steps_of(checked)
            step = listing(steps)
            steps.remove(step)
            steps.insert(steps.index(find(steps, "actions/cache/restore")), step)

        def twice(checked):
            steps = steps_of(checked)
            steps.insert(steps.index(listing(steps)) + 1, copy.deepcopy(listing(steps)))

        for change in (missing, late, early, twice):
            with self.subTest(change=change.__name__):
                self.assertRefused(change, "expected one list step of the restored files just after the restore")

        def conditional(checked):
            listing(steps_of(checked))["if"] = SAVE_CONDITION

        def other_folder(checked):
            listing(steps_of(checked))["env"] = {"COMPOSER_CACHE_FILES": "${{ runner.temp }}"}

        for change in (conditional, other_folder):
            with self.subTest(change=change.__name__):
                self.assertRefused(change, "expected the list step of")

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

        self.assertRefused(late, "expected the content check just before the ref step and the save")
        self.assertRefused(conditional, "on each branch")
        self.assertRefused(composer_after, "expected no Composer command after the content check")

    def test_refuses_a_save_or_another_key_in_a_reader_of_the_harness_cache(self):
        def save(checked):
            steps = steps_of(checked, job="mutation")
            steps.append(copy.deepcopy(find(steps_of(checked), "actions/cache/save")))

        def other_key(checked):
            steps = steps_of(checked, job="mutation")
            index = steps.index(find(steps, "actions/cache/restore"))
            steps[index] = copy.deepcopy(steps[index])
            steps[index]["with"]["key"] = steps[index]["with"]["key"].replace("composer-check-", "composer-mutation-")

        self.assertRefused(save, "composer.yml mutation: expected one locate, one restore, one check and no save step")
        self.assertRefused(other_key, "composer.yml mutation: expected the key")

    def test_refuses_a_package_or_a_cache_in_the_manifest_check(self):
        def install(checked):
            steps_of(checked, job="batches").append({"run": "composer install"})

        def restore(checked):
            steps_of(checked, job="batches").append(copy.deepcopy(find(steps_of(checked), "actions/cache/restore")))

        self.assertRefused(install, "composer.yml batches: expected the commands")
        self.assertRefused(restore, "composer.yml batches: expected no cache in a job without package")

    def test_refuses_a_tolerated_failure(self):
        self.assertRefused(lambda checked: find(steps_of(checked), "actions/cache/save").update({"continue-on-error": "true"}),
                           "expected each step to fail the job")

    def test_refuses_a_cache_in_a_job_without_composer(self):
        def change(checked):
            restore = find(steps_of(checked), "actions/cache/restore")
            steps_of(checked, "conformance.yml", "latest").append(copy.deepcopy(restore))

        self.assertRefused(change, "expected no cache in a job without Composer")


ARCHIVE_NAME = "0123456789abcdef0123456789abcdef01234567.zip"
# Two packages of the install of the repository, in vendor/composer/installed.json.
INSTALLED_PACKAGES = ("psr/container", "psr/log")


def package_zip(path, package):
    """Writes a ZIP of the files of a package that the repository installed, as Composer downloads it."""
    path.parent.mkdir(parents=True, exist_ok=True)
    source = ROOT / "vendor" / package
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as archive:
        for file in sorted(source.rglob("*")):
            if file.is_file():
                archive.write(file, f"{package.replace('/', '-')}-fixture/{file.relative_to(source)}")
    return path


def corrupted(path):
    """Changes one byte of the compressed data of the largest file of a ZIP. Its structure stays."""
    with zipfile.ZipFile(path) as archive:
        member = max(archive.infolist(), key=lambda info: info.compress_size)
    data = bytearray(path.read_bytes())
    name_length, extra_length = (int.from_bytes(data[member.header_offset + offset:][:2], "little")
                                 for offset in (26, 28))
    start = member.header_offset + 30 + name_length + extra_length
    data[start + member.compress_size // 2] ^= 0xFF
    return bytes(data)


def repository(folder):
    """Makes a Git repository that holds a copy of the check and of composer.json, and gives the copy of the check.
    The check reads the files of the repository of its copy, so the tests do not need a checkout of the project."""
    script = folder / "scripts/check-composer-cache.sh"
    script.parent.mkdir(parents=True)
    shutil.copy2(CHECK_SCRIPT, script)
    shutil.copy(ROOT / "composer.json", folder / "composer.json")
    subprocess.run(["git", "init", "-q", str(folder)], check=True)
    subprocess.run(["git", "-C", str(folder), "add", "."], check=True)
    return script


class ContentCheck(TestCase):
    """Runs a copy of scripts/check-composer-cache.sh in a Git repository, with a stub composer on a fixture runner."""

    def setUp(self):
        self.addCleanup(self.cleanup)
        self.work = Path(tempfile.mkdtemp()).resolve()
        self.repository = self.work / "repository"
        self.script = repository(self.repository)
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
        self.record(self.workspace / "bookstack-full-mcp")
        for package in INSTALLED_PACKAGES:
            package_zip(self.files / package / ARCHIVE_NAME, package)
        # The list of a job without a restored cache.
        self.list = self.runner_temp / RESTORED_LIST
        self.list.write_bytes(b"")

    def record(self, project):
        """Gives the project the install record of the repository."""
        record = project / "vendor/composer/installed.json"
        record.parent.mkdir(parents=True)
        shutil.copy(ROOT / "vendor/composer/installed.json", record)
        return record

    def cleanup(self):
        subprocess.run(["chmod", "-R", "u+rwx", str(self.work)], check=False)
        subprocess.run(["rm", "-rf", "--", str(self.work)], check=True)

    def archive(self, package, name=ARCHIVE_NAME, content=b"PK\x03\x04fixture"):
        path = self.files / package / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content)
        return path

    def run_check(self, folder=None, files=None, home=None, options=()):
        folder = str(folder or self.files)
        env = {
            "PATH": f"{self.work / 'bin'}{os.pathsep}{os.environ['PATH']}",
            "GITHUB_WORKSPACE": str(self.workspace),
            "RUNNER_TEMP": str(self.runner_temp),
            "STUB_HOME": str(home or self.home),
            "STUB_FILES": str(files or folder),
        }
        return subprocess.run([str(self.script), *options, folder], cwd=ROOT, env=env,
                              capture_output=True, text=True, check=False)

    def run_list(self, **arguments):
        """Runs the list step, as just after the restore. The test fails if the step fails."""
        result = self.run_check(options=("--list",), **arguments)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return result

    def assertRefused(self, message, **arguments):
        result = self.run_check(**arguments)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn(message, result.stderr)

    def test_lists_the_path_and_the_sha256_of_each_restored_file(self):
        result = self.run_list()
        self.assertIn("2 restored files", result.stdout)
        expected = sorted(f"{hashlib.sha256((self.files / package / ARCHIVE_NAME).read_bytes()).hexdigest()}  "
                          f"{package}/{ARCHIVE_NAME}" for package in INSTALLED_PACKAGES)
        self.assertEqual(sorted(self.list.read_bytes().decode().split("\0")[:-1]), expected)

    def test_lists_no_file_without_a_restored_cache(self):
        subprocess.run(["rm", "-rf", "--", str(self.files)], check=True)
        self.list.unlink()
        result = self.run_list()
        self.assertIn("0 restored files", result.stdout)
        self.assertEqual(self.list.read_bytes(), b"")

    def test_accepts_an_unchanged_restored_file(self):
        package_zip(self.files / "acme/restored" / ARCHIVE_NAME, INSTALLED_PACKAGES[0])
        self.run_list()
        result = self.run_check()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("3 package archives", result.stdout)

    def test_refuses_a_restored_file_that_changed(self):
        path = package_zip(self.files / "acme/restored" / ARCHIVE_NAME, INSTALLED_PACKAGES[0])
        self.run_list()
        package_zip(path, INSTALLED_PACKAGES[1])
        self.assertTrue(zipfile.is_zipfile(path))
        self.assertRefused(f"acme/restored/{ARCHIVE_NAME} is not an archive of a package "
                           f"that Composer installed in this job, and not a restored file with the same SHA-256")

    def test_applies_the_other_rules_to_the_restored_files(self):
        cases = (
            ("vendor/package", ARCHIVE_NAME, b"PK\x03\x04fixture", "is not a valid ZIP archive"),
            ("release", "bookstack-full-mcp-v0.2.0-fixture.zip", b"PK\x03\x04fixture", "is a module ZIP"),
            ("vendor/package", "autoload.php", b"<?php", "is not a package archive of Composer"),
            ("vendor/package", "auth.json", b"{}", "is a Composer configuration file"),
        )
        for package, name, content, message in cases:
            with self.subTest(name=f"{package}/{name}"):
                path = self.archive(package, name, content)
                self.run_list()
                self.assertRefused(f"{package}/{name} {message}")
                path.unlink()

    def test_refuses_an_unknown_package_with_a_list_of_restored_files(self):
        self.run_list()
        self.assertGreater(self.list.stat().st_size, 0)
        package_zip(self.files / "acme/unknown" / ARCHIVE_NAME, INSTALLED_PACKAGES[0])
        self.assertRefused(f"acme/unknown/{ARCHIVE_NAME} is not an archive of a package "
                           f"that Composer installed in this job")

    def test_refuses_a_missing_or_unreadable_list(self):
        self.list.unlink()
        self.assertRefused(f"{self.list} is missing")
        for content in (b"not a list\0", b"0" * 64 + b"  psr/log\n", b"g" * 64 + b"  psr/log/x.zip\0"):
            with self.subTest(content=content):
                self.list.write_bytes(content)
                self.assertRefused(f"{self.list} is not a list of SHA-256 sums")

    def test_accepts_package_archives(self):
        for package in INSTALLED_PACKAGES:
            self.assertTrue(zipfile.is_zipfile(self.files / package / ARCHIVE_NAME))
        result = self.run_check()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("2 package archives", result.stdout)

    def test_accepts_an_install_in_the_runner_temp_folder(self):
        shutil.move(self.workspace / "bookstack-full-mcp", self.runner_temp / "composer-harness")
        result = self.run_check()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_refuses_a_zip_with_an_invalid_structure(self):
        path = self.files / INSTALLED_PACKAGES[0] / ARCHIVE_NAME
        valid = path.read_bytes()
        for label, content in (("signature only", b"PK\x03\x04fixture"), ("truncated", valid[:len(valid) // 2]),
                               ("corrupted data", corrupted(path))):
            with self.subTest(label=label):
                path.write_bytes(content)
                self.assertTrue(content.startswith(b"PK\x03\x04"))
                self.assertRefused(f"{INSTALLED_PACKAGES[0]}/{ARCHIVE_NAME} is not a valid ZIP archive")

    def test_refuses_an_archive_of_a_package_that_no_install_of_the_job_has(self):
        package_zip(self.files / "acme/unknown" / ARCHIVE_NAME, INSTALLED_PACKAGES[0])
        self.assertRefused(f"acme/unknown/{ARCHIVE_NAME} is not an archive of a package "
                           f"that Composer installed in this job")

    def test_refuses_an_install_out_of_the_workspace_and_the_runner_temp_folder(self):
        shutil.move(self.workspace / "bookstack-full-mcp", self.work / "elsewhere")
        self.assertRefused(f"/{ARCHIVE_NAME} is not an archive of a package that Composer installed in this job")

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
        self.archive("vendor/package", content=(self.repository / "composer.json").read_bytes())
        self.assertRefused(f"vendor/package/{ARCHIVE_NAME} is a file of the repository")

    def test_refuses_the_cache_when_git_cannot_list_the_files_of_the_repository(self):
        # git ls-files fails on an index that is not an index.
        (self.repository / ".git/index").write_bytes(b"not an index")
        for label, change in (("valid cache", lambda: None),
                              ("archive that is not a ZIP", lambda: self.archive("vendor/package", content=b"not a zip"))):
            with self.subTest(cache=label):
                change()
                result = self.run_check()
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                refusals = [line for line in result.stderr.splitlines() if line.startswith("Refused Composer cache:")]
                self.assertEqual(refusals, [f"Refused Composer cache: git could not list the files of "
                                            f"{self.repository}."], result.stderr)
                self.assertEqual(result.stdout, "")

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


class RealInstall(TestCase):
    """Runs the list step and the check around real composer installs. The first job downloads two packages
    into an empty cache. A second job restores this cache, and its install needs one package only."""

    def setUp(self):
        self.work = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.work)
        self.cache = self.work / "home/.cache/composer"
        self.check = repository(self.work / "repository")

    def job(self, name, require):
        """Gives the environment of a new job, with its own workspace and runner temp folder, and its project."""
        workspace, runner_temp = self.work / name / "workspace", self.work / name / "runner-temp"
        project = workspace / "project"
        for folder in (project, runner_temp):
            folder.mkdir(parents=True)
        (project / "composer.json").write_text(f'{{"require": {require}}}\n', encoding="utf-8")
        env = {
            "PATH": os.environ["PATH"],
            "HOME": str(self.work / "home"),
            "COMPOSER_HOME": str(self.work / "home/.composer"),
            "COMPOSER_CACHE_DIR": str(self.cache),
            "GITHUB_WORKSPACE": str(workspace),
            "RUNNER_TEMP": str(runner_temp),
        }
        return env, project, runner_temp / RESTORED_LIST

    def files(self, env):
        return subprocess.run(["composer", "config", "cache-files-dir"], cwd=ROOT, env=env,
                              check=True, capture_output=True, text=True).stdout.strip()

    def script(self, env, *arguments):
        return subprocess.run([str(self.check), *arguments, self.files(env)], cwd=ROOT, env=env,
                              capture_output=True, text=True, check=False)

    def install(self, env, project):
        subprocess.run(["composer", "install", "--no-interaction", "--no-progress"], cwd=project, env=env,
                       check=True, capture_output=True)

    def first_job(self):
        env, project, _ = self.job("first", '{"psr/container": "2.0.2", "psr/log": "3.0.2"}')
        listed = self.script(env, "--list")
        self.assertEqual(listed.returncode, 0, listed.stdout + listed.stderr)
        self.assertIn("0 restored files", listed.stdout)
        self.install(env, project)
        return env

    def test_accepts_the_cache_of_a_real_install(self):
        env = self.first_job()
        files = self.files(env)
        archives = sorted(Path(files).rglob("*.zip"))
        self.assertEqual([path.parent.relative_to(files).as_posix() for path in archives], list(INSTALLED_PACKAGES))
        result = self.script(env)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("2 package archives", result.stdout)

    def test_accepts_a_restored_archive_that_the_job_does_not_install(self):
        self.first_job()
        env, project, restored = self.job("second", '{"psr/container": "2.0.2"}')
        listed = self.script(env, "--list")
        self.assertEqual(listed.returncode, 0, listed.stdout + listed.stderr)
        self.assertIn("2 restored files", listed.stdout)
        self.install(env, project)
        result = self.script(env)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("2 package archives", result.stdout)

        restored.write_bytes(b"")
        result = self.script(env)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        archive = next(Path(self.files(env), "psr/log").glob("*.zip"))
        self.assertIn(f"psr/log/{archive.name} is not an archive of a package that Composer installed in this job",
                      result.stderr)


class Documentation(TestCase):
    def setUp(self):
        self.text = " ".join(GUIDE.read_text(encoding="utf-8").split())

    def test_gives_the_exact_rule(self):
        self.assertNotIn("CI keeps no artifact and no cache", self.text)
        self.assertIn(" ".join(RULE.split()), self.text)

    def test_cites_the_sources(self):
        for source in (SETUP_PHP_SOURCE, GITHUB_SOURCE, SAVE_SOURCE, EXPRESSIONS_SOURCE, BASH_SOURCE, UNZIP_SOURCE):
            with self.subTest(source=source):
                self.assertIn(source, self.text)
        self.assertIn("Cache Composer Dependencies", self.text)
        self.assertIn("Dependency caching reference", self.text)

    def test_checks_the_artifacts_and_the_caches_of_the_first_run(self):
        self.assertIn('gh api "repos/{owner}/{repo}/actions/runs/$run/artifacts" --jq .total_count', self.text)
        self.assertIn("gh api --paginate \"repos/{owner}/{repo}/actions/caches\" "
                      "--jq '.actions_caches[] | [.ref, .key] | @tsv'", self.text)
        self.assertNotIn("a key that starts with `Linux-composer-`", self.text)
        self.assertNotIn("and the six keys are different.", self.text)
        self.assertNotIn("The block compares this key with the `Cache saved with key:` line", self.text)
        for sentence in (
                "For each of the six `BookStack host` jobs, the block computes the primary key that the checkout "
                "gives:",
                "The block accepts this key for a job if one of these two conditions is true: "
                "- The save step of the job saved the key. The log of the job has the line "
                "`Cache saved with key:` with this key. "
                f"[`actions/cache/save`]({SAVED_LINE_SOURCE}) logs this line only when `saveCache` gives a cache ID. "
                "When the key exists already, the job logs no such line. "
                "- The restore step of the job restored exactly this key. The log of the job has the line "
                "`Cache restored from key:` with this key. "
                f"[`actions/cache/restore`]({RESTORED_LINE_SOURCE}) logs this line with the key of the restored "
                "cache. "
                "In the two cases, the caches of the ref `refs/heads/main` must have the key.",
                "A `Cache saved with key:` line with another key makes the block fail. "
                "Without a `Cache saved with key:` line, a `Cache restored from key:` line with another key makes "
                "the block fail.",
                "A `FAIL` line gives the job and the expected key.",
                "The block ends with `The six keys are the expected keys.` and gives no `FAIL` line.",
                "section [hashFiles](" + HASHFILES_DOCUMENTATION + ") of the expressions reference",
                HASHFILES_SOURCE):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, self.text)

    def test_compares_the_module_zip_line_with_the_manifest_of_the_same_job(self):
        self.assertIn("In each job, compare the SHA-256 of the `Module ZIP:` line with the `zip_sha256` value of the "
                      "`release.json` of the same job.", self.text)
        self.assertNotIn("give the SHA-256 of `zip_sha256`", self.text)

    def test_limits_the_exit_code_of_the_block_to_the_keys(self):
        section = " ".join(first_run_section().split())
        self.assertIn("The exit code of the block covers only the keys. After the end of the run, check the "
                      "conclusion, the jobs, the artifacts and the ZIPs by hand, with the lines above.", section)
        self.assertNotIn("The log has no ZIP content.", self.text)

    def test_requires_an_ended_run_with_its_caches(self):
        section = " ".join(first_run_section().split())
        self.assertIn("Run the block after the end of the run. The check is valid only if GitHub did not delete "
                      f"the caches of the run, section [Usage limits and eviction policy]({EVICTION_SOURCE}) of the "
                      "Dependency caching reference.", section)

    def test_describes_the_downloads_the_saved_caches_and_the_restore_key(self):
        for sentence in (
                "Composer still downloads the archives that are not in the cache.",
                "A cache that these workflows save never holds `vendor`, the ZIP, a file of the repository or a "
                "Composer configuration:",
                "The restore key is the start of the key: the runner OS, the workflow, the job and each matrix "
                "value."):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, self.text)
        for sentence in ("The cache never holds", "The restore key is the start of the key, up to the matrix values."):
            with self.subTest(sentence=sentence):
                self.assertNotIn(sentence, self.text)

    def test_keeps_the_zip_checks_in_the_build_and_checks_section(self):
        guide = GUIDE.read_text(encoding="utf-8")
        build = " ".join(guide.split("## Build and checks", 1)[1].split("### Composer cache", 1)[0].split())
        cache = " ".join(guide.split("### Composer cache", 1)[1].split("\n### ", 1)[0].split())
        for sentence in ("Each job checks the ZIP with `sha256sum -c SHA256SUMS`.",
                         "`tests/Http/bin/data-loss-mutation.sh` shows that this check fails when the module data is "
                         "lost.",
                         "Each build is a different ZIP.",
                         "Compare the SHA-256 of a job only with the `Module ZIP:` line of the same job."):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, build)
                self.assertNotIn(sentence, cache)

    def test_tells_the_save_rule_only_in_the_composer_cache_section_with_a_link_from_the_summary(self):
        self.assertEqual(save_rule_problems(GUIDE.read_text(encoding="utf-8")), [])
        self.assertIn(" ".join(RULE.split()) + " The section [Composer cache](#composer-cache) gives the full rule "
                      "of the cache.", self.text)

    def test_refuses_the_save_rule_out_of_the_composer_cache_section(self):
        guide = GUIDE.read_text(encoding="utf-8")
        title, rest = guide.split("\n", 1)
        for ref, verb in itertools.product(("`main`", "`refs/heads/main`"), ("saves", "stores")):
            line = f"Only a run on {ref} {verb} the Composer cache."
            for where, changed in (("before", f"{title}\n{line}\n{rest}"), ("after", f"{guide}{line}\n")):
                with self.subTest(line=line, where=where):
                    self.assertIn(line, save_rule_problems(changed))

    def test_refuses_the_save_rule_after_a_title_that_ends_the_composer_cache_section(self):
        guide = GUIDE.read_text(encoding="utf-8")
        stores = "Only a run on `main` stores the Composer cache."
        keeps = "A run on `main` keeps the Composer cache."
        for title, line in (("## Cache notes", stores), ("## Cache notes", keeps), ("Cache notes\n---", stores)):
            changed = guide.replace(f"\n{FIRST_RUN}\n", f"\n{title}\n\n{line}\n\n{FIRST_RUN}\n", 1)
            with self.subTest(title=title, line=line):
                self.assertNotEqual(changed, guide)
                self.assertIn(line, save_rule_problems(changed))

    def test_describes_the_rule_of_the_restored_files(self):
        for sentence in (
                "Just after the restore, `scripts/check-composer-cache.sh --list` writes the path and the SHA-256 "
                "of each restored file to the runner temp folder.",
                "The check fails if the list is missing or unreadable.",
                "Cache key matching", "Restrictions for accessing a cache"):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, self.text)

    def test_gives_one_rule_with_two_conditions_then_the_rules_of_the_two_cases(self):
        rule = ("The check accepts a package archive if one of these two conditions is true: "
                "- A Composer install of the job, in the workspace or in the runner temp folder, installed the "
                "package of the archive. "
                "The archive `VENDOR/PACKAGE/SHA1.zip` is an archive of the package `VENDOR/PACKAGE`. "
                "The check reads the packages in the `vendor/composer/installed.json` file of each install. "
                "- The list of the restored files has the path and the SHA-256 of the archive. "
                "In the two cases, the archive must be a valid ZIP.")
        self.assertIn(rule, self.text)
        self.assertIn("In the two cases, the check also refuses a module ZIP and any other file than a package "
                      "archive of Composer.", self.text)
        for sentence in ("must have installed the package of each archive",
                         "Each other rule of the check applies also to the restored files.",
                         "The check accepts a file that has the path and the SHA-256 of a line of this list."):
            with self.subTest(sentence=sentence):
                self.assertNotIn(sentence, self.text)

    def test_describes_the_restore_key_as_a_fallback_after_the_primary_key(self):
        for sentence in (
                "The restore step searches first for a cache with the primary key, and then for the most recent "
                "cache whose key starts with the restore key.",
                "It searches the current branch first, and then the default branch, `main`.",
                f"section [Cache key matching]({KEY_MATCHING_SOURCE})"):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, self.text)
        self.assertNotIn("A job restores the most recent cache of its branch or of `main` with the same prefix.",
                         self.text)

    def test_restores_before_the_first_composer_command_that_installs_dependencies(self):
        self.assertIn("before the first Composer command that installs dependencies", self.text)
        self.assertEqual(len(re.findall(r"before (?:the|its) first Composer command", self.text)), 1,
                         "Expected the time of the restore in one place only")

    def test_requires_an_authenticated_github_cli_session_before_the_block(self):
        section = first_run_section()
        before = section[:section.index(f"```sh\n{first_run_block()}")]
        self.assertIn("\n```sh\ngh auth status --hostname github.com\n```\n", before)
        before = " ".join(before.split())
        for sentence in (
                "The block below needs a [GitHub CLI](https://cli.github.com/) session with read access to the logs "
                "and the caches of the GitHub Actions runs of the repository.",
                f"The REST API reference gives this access for [the run logs]({LOGS_ACCESS_SOURCE}) "
                f"and [the caches]({CACHES_ACCESS_SOURCE}).",
                "The command gives the active account of `github.com`.",
                "It exits with 1 when this account has an authentication problem, "
                f"in the manual page [gh auth status]({GH_AUTH_STATUS_SOURCE})."):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, before)

    def test_gives_one_hash_for_the_set_of_files_then_the_rule_for_one_file(self):
        self.assertNotIn("the SHA-256 of the SHA-256 of each file", self.text)
        rule = ("`hashFiles` gives one SHA-256 hash for the set of files that its pattern finds, "
                f"section [hashFiles]({HASHFILES_DOCUMENTATION}) of the expressions reference. "
                "This section tells that `hashFiles` calculates the SHA-256 of each file, and then the final "
                "SHA-256 from these hashes. "
                f"The [code of `hashFiles`]({HASHFILES_SOURCE}) of the runner adds the binary SHA-256 of each file "
                "to the final SHA-256. "
                "Thus, for the one file `composer.lock`, the hash is the SHA-256 of the binary SHA-256 of the file.")
        self.assertIn(rule, self.text)

    def test_gives_a_source_and_one_meaning_for_each_rule_of_the_cache(self):
        for sentence in (
                "of the setup-php README, with two differences:",
                f"The section [Best practices for using caches securely]({BEST_PRACTICES_SOURCE}) of the "
                "Dependency caching reference gives the reason for this rule:",
                "section Compound Commands,",
                "Each job sets `COMPOSER_CACHE_DIR` to `~/.cache/composer`, out of the Composer home, `~/.composer`.",
                "functions `set_composer_auth_helper` and `update_auth_json` of "
                f"[`add_tools.sh`]({AUTH_JSON_SOURCE})",
                f"in its section [Restrictions for accessing a cache]({RESTRICTIONS_SOURCE})",
                "On each branch, `scripts/check-composer-cache.sh` checks the folder in the step before the save.",
                "The save comes after the check, so each restored file passed the check in an earlier run on `main`.",
                "The save step has no status check function, so it runs only if all the steps before it passed, "
                f"section [Status check functions]({STATUS_CHECK_SOURCE}) of the expressions reference.",
                f"replaces `{{owner}}` and `{{repo}}` with the repository of the current folder, "
                f"in the manual page [gh api]({GH_API_SOURCE}).",
                "go to a clean clone of the GitHub repository, at the integrated commit."):
            with self.subTest(sentence=sentence):
                self.assertIn(sentence, self.text)
        for sentence in ("with two limits:", "Before the save, on each branch,",
                         "Only `main` saves a cache, and only after the check",
                         "The restore key keeps the workflow, the job and the matrix values.",
                         "- The key holds", "- A job that fails does not save."):
            with self.subTest(sentence=sentence):
                self.assertNotIn(sentence, self.text)


# The closed list of the lines of the guide that name main or the default branch, in their order. The first five are
# in the section Composer cache, and the save rule is the first of them. The last five are in the procedure for the
# first run.
MAIN_LINES = (
    "- Only a run on `refs/heads/main` that is not a `pull_request` saves this folder with `actions/cache/save`.",
    "  Thus `github.ref == 'refs/heads/main'` is also true for a branch `Main` or `MAIN`.",
    "  A Bash step compares `GITHUB_REF` with `refs/heads/main`, with case, and the save runs only when they are "
    "equal.",
    "  It searches the current branch first, and then the default branch, `main`.",
    "  The save comes after the check, so each restored file passed the check in an earlier run on `main`.",
    "On the first `push` run on `main` after the integration, go to a clean clone of the GitHub repository, at the "
    "integrated commit.",
    'run=$(gh run list --workflow bookstack.yml --branch main --event push --commit "$sha" \\',
    '        if ! grep -qxF "refs/heads/main"$\'\\t\'"$key" <<< "$caches"; then',
    '            echo "FAIL $job: refs/heads/main has no cache with the expected key $key." >&2',
    "In the two cases, the caches of the ref `refs/heads/main` must have the key.",
)


def save_rule_problems(guide):
    """Gives the lines of the guide that name main or the default branch and are not in MAIN_LINES, the lines of
    MAIN_LINES that are missing, and a problem if the lines are in another order.

    A test that searches for words cannot find each paraphrase of the save rule, and each split of the guide into
    sections misses a type of title. Thus the lines of the full guide that name main or the default branch must be
    exactly MAIN_LINES. A paraphrase that names neither main nor the default branch is not found."""
    ref = re.compile(r"\bmain\b|\bdefault branch\b", re.IGNORECASE)
    lines = [line for line in guide.splitlines() if ref.search(line)]
    found, expected = Counter(lines), Counter(MAIN_LINES)
    problems = (list((found - expected).elements())
                + [f"Missing line: {line}" for line in (expected - found).elements()])
    if not problems and lines != list(MAIN_LINES):
        problems.append("The lines that name main are not in the order of MAIN_LINES.")
    return problems


def first_run_section():
    """Gives the procedure for the first run, up to the next section of the guide."""
    return GUIDE.read_text(encoding="utf-8").split(FIRST_RUN, 1)[1].split("\n## ", 1)[0]


def first_run_block():
    """Gives the sh block of the procedure for the first run that reads the run, as a reader copies it."""
    blocks = re.findall(r"^```sh\n(.*?)^```$", first_run_section(), re.M | re.S)
    return next(block for block in blocks if "gh run list" in block)


def hash_files(path):
    """hashFiles for one file: the SHA-256 of the binary SHA-256 of the file, HASHFILES_SOURCE."""
    return hashlib.sha256(hashlib.sha256(path.read_bytes()).digest()).hexdigest()


def host_keys(checkout):
    """Gives the name and the primary key of each BookStack host job, from the workflow and the lock of the checkout."""
    job = load((checkout / ".github/workflows/bookstack.yml").read_text(encoding="utf-8"))["jobs"]["host"]
    matrix = job["strategy"]["matrix"]
    keys = {}
    for php, resolution in itertools.product(matrix["php"], matrix["resolution"]):
        expand = lambda text: (text.replace("${{ runner.os }}", "Linux").replace("${{ matrix.php }}", php)
                               .replace("${{ matrix.resolution }}", resolution))
        key = expand(expected_key("bookstack.yml", "host", job)).replace(
            "${{ hashFiles('bookstack-full-mcp/composer.lock') }}", hash_files(checkout / "composer.lock"))
        keys[expand(job["name"])] = key
    return keys


# gh run view --log writes each line as "<job name>\t<step name>\t<line>", in displayLogSegments of
# https://github.com/cli/cli/blob/v2.108.0/pkg/cmd/run/view/view.go
GH_STUB = """#!/usr/bin/env bash
printf '%s\\n' "$*" >> "$STUB_CALLS"
case "$*" in
  "run list --workflow bookstack.yml --branch main --event push --commit $STUB_SHA --json databaseId --jq .[0].databaseId")
    echo "$STUB_RUN" ;;
  "run view $STUB_RUN --json databaseId,attempt --jq "*) echo "Run $STUB_RUN, attempt 1" ;;
  "run view $STUB_RUN --json conclusion --jq .conclusion") echo success ;;
  "run view $STUB_RUN --json jobs --jq "*) cat "$STUB_JOBS" ;;
  "run view $STUB_RUN --log") cat "$STUB_LOG" ;;
  "api repos/{owner}/{repo}/actions/runs/$STUB_RUN/artifacts --jq .total_count") echo 0 ;;
  "api --paginate repos/{owner}/{repo}/actions/caches --jq "*) cat "$STUB_CACHES" ;;
  *) echo "unexpected gh $*" >&2; exit 9 ;;
esac
"""


# Wrong keys: another prefix, another hash of composer.lock, another BookStack commit.
KEY_CHANGES = {
    "prefix": lambda key: key.replace("Linux-composer-bookstack-host-", "Linux-composer-bookstack-hosts-"),
    "lock hash": lambda key: key[:-64] + "0" * 64,
    "BookStack commit": lambda key: re.sub(r"-bookstack-[0-9a-f]{40}-", "-bookstack-" + "e" * 40 + "-", key),
}


class FirstRun(TestCase):
    """Runs the block of the procedure for the first run in a checkout, with a stub gh that gives a fixture run."""

    run_id = "52002244553"

    def setUp(self):
        self.work = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.work)
        self.checkout = self.work / "checkout"
        (self.checkout / ".github/workflows").mkdir(parents=True)
        shutil.copy(WORKFLOWS / "bookstack.yml", self.checkout / ".github/workflows/bookstack.yml")
        shutil.copy(ROOT / "composer.lock", self.checkout / "composer.lock")
        (self.work / "bin").mkdir()
        (self.work / "bin/gh").write_text(GH_STUB, encoding="utf-8")
        (self.work / "bin/gh").chmod(0o755)

    def commit(self):
        """Commits the checkout and gives its SHA."""
        git = ["git", "-C", str(self.checkout), "-c", "user.name=fixture", "-c", "user.email=fixture@example.invalid"]
        subprocess.run([*git, "init", "-q"], check=True)
        subprocess.run([*git, "add", "."], check=True)
        subprocess.run([*git, "commit", "-q", "--allow-empty", "-m", "fixture"], check=True)
        return subprocess.run([*git, "rev-parse", "HEAD"], check=True, capture_output=True, text=True).stdout.strip()

    def run_block(self, keys, saved, restored, listed):
        """Runs the block. saved and restored give the key that the log of each job saves and restores, or None.
        listed gives the ref and the key of each cache."""
        self.sha = self.commit()
        log = []
        for job, key in keys.items():
            restore = (f"Cache restored from key: {restored[job]}" if restored.get(job)
                       else f"Cache not found for input keys: {key}, {key.rsplit('-bookstack-', 1)[0]}-")
            log.append(f"{job}\tRestore the Composer cache of package archives\t2026-12-27T10:00:00.0000000Z {restore}")
            if saved.get(job):
                log.append(f"{job}\tSave the Composer cache from main\t2026-12-27T10:20:00.0000000Z "
                           f"Cache saved with key: {saved[job]}")
        files = {
            "STUB_LOG": "\n".join(log) + "\n",
            "STUB_CACHES": "".join(f"{ref}\t{key}\n" for ref, key in listed),
            "STUB_JOBS": "".join(f"{job}\tsuccess\n" for job in keys),
        }
        env = {"PATH": f"{self.work / 'bin'}{os.pathsep}{os.environ['PATH']}", "HOME": str(self.work),
               "STUB_SHA": self.sha, "STUB_RUN": self.run_id, "STUB_CALLS": str(self.work / "calls")}
        for name, content in files.items():
            (self.work / name).write_text(content, encoding="utf-8")
            env[name] = str(self.work / name)
        result = subprocess.run(["bash", "-c", first_run_block()], cwd=self.checkout, env=env,
                                capture_output=True, text=True, check=False)
        self.assertNotIn("unexpected gh", result.stderr)
        return result

    def run_with(self, change_saved=None, change_listed=None, change_restored=None, created=True):
        """Runs the block on a run whose jobs saved their keys, or restored them exactly if created is False."""
        keys = host_keys(self.checkout)
        saved = dict(keys) if created else {}
        restored = {} if created else dict(keys)
        listed = [("refs/heads/DEV-1", "Linux-composer-other-key"), *(("refs/heads/main", key) for key in keys.values())]
        if change_saved:
            change_saved(saved)
        if change_restored:
            change_restored(restored)
        if change_listed:
            listed = change_listed(listed)
        return keys, self.run_block(keys, saved, restored, listed)

    def assertPasses(self, result):
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertNotIn("FAIL ", result.stderr)
        self.assertTrue(result.stdout.endswith("The six keys are the expected keys.\n"), result.stdout)

    def assertFailsFor(self, job, result, key=None):
        self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertNotIn("The six keys are the expected keys.", result.stdout)
        failed = [line for line in result.stderr.splitlines() if line.startswith("FAIL ")]
        self.assertTrue(failed, result.stderr)
        self.assertTrue(all(line.startswith(f"FAIL {job}: ") for line in failed), result.stderr)
        if key:
            self.assertTrue(all(key in line for line in failed), result.stderr)

    def test_is_valid_bash(self):
        result = subprocess.run(["bash", "-n"], input=first_run_block(), capture_output=True, text=True, check=False)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotRegex(first_run_block(), r"<[^<>\n]*>", "Expected no placeholder in the block")

    def test_shows_the_run_and_its_attempt(self):
        self.assertIn("gh run view \"$run\" --json databaseId,attempt --jq ", first_run_block())
        _, result = self.run_with()
        self.assertEqual(result.stdout.splitlines()[0], f"Run {self.run_id}, attempt 1", result.stdout)

    def test_accepts_a_key_that_the_job_saved(self):
        keys, result = self.run_with()
        self.assertPasses(result)

    def test_accepts_a_saved_key_after_the_restore_of_an_older_key(self):
        def older(restored):
            restored.update({job: key[:-64] + "0" * 64 for job, key in host_keys(self.checkout).items()})

        _, result = self.run_with(change_restored=older)
        self.assertPasses(result)

    def test_accepts_an_existing_key_that_the_job_restored_exactly(self):
        _, result = self.run_with(created=False)
        self.assertPasses(result)

    def test_fails_and_names_the_job_when_its_restored_key_differs(self):
        for job in host_keys(self.checkout):
            for change, rewrite in KEY_CHANGES.items():
                with self.subTest(job=job, change=change):
                    def change_restored(restored):
                        restored[job] = rewrite(restored[job])

                    _, result = self.run_with(change_restored=change_restored, created=False)
                    self.assertFailsFor(job, result)

    def test_fails_and_names_the_job_when_its_saved_key_differs_after_an_exact_restore(self):
        job, key = next(iter(host_keys(self.checkout).items()))

        def change_saved(saved):
            saved[job] = KEY_CHANGES["lock hash"](key)

        _, result = self.run_with(change_saved=change_saved, created=False)
        self.assertFailsFor(job, result)

    def test_fails_and_gives_the_job_and_the_expected_key_without_a_save_or_an_exact_restore(self):
        job, key = next(iter(host_keys(self.checkout).items()))
        _, result = self.run_with(change_saved=lambda saved: saved.update({job: None}))
        self.assertFailsFor(job, result, key)

    def test_reads_the_commit_and_the_run_with_commands(self):
        _, result = self.run_with()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        calls = (self.work / "calls").read_text(encoding="utf-8")
        self.assertIn(f" --commit {self.sha} ", calls)
        self.assertIn(f"run view {self.run_id} --log", calls)

    def test_gives_the_expected_key_of_each_job(self):
        keys, result = self.run_with()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(len(keys), 6)
        for job, key in keys.items():
            with self.subTest(job=job):
                self.assertRegex(key, r"^Linux-composer-bookstack-host-8\.[345]-(locked|latest)-bookstack-[0-9a-f]{40}"
                                      r"-[0-9a-f]{64}$")
                self.assertIn(f"{job}: expected key {key}\n", result.stdout)
        self.assertTrue(result.stdout.endswith("The six keys are the expected keys.\n"), result.stdout)

    def test_computes_the_keys_from_the_checkout(self):
        workflow = self.checkout / ".github/workflows/bookstack.yml"
        text = workflow.read_text(encoding="utf-8")
        commit = BOOKSTACK_FETCH.search(text)[1]
        workflow.write_text(text.replace(commit, "f" * 40), encoding="utf-8")
        (self.checkout / "composer.lock").write_text("{}\n", encoding="utf-8")
        keys, result = self.run_with()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        for job, key in keys.items():
            with self.subTest(job=job):
                self.assertIn(f"-bookstack-{'f' * 40}-{hash_files(self.checkout / 'composer.lock')}", key)
                self.assertIn(f"{job}: expected key {key}\n", result.stdout)

    def test_uses_the_matrix_of_the_workflow(self):
        matrix = workflows()["bookstack.yml"]["jobs"]["host"]["strategy"]["matrix"]
        block = first_run_block()
        self.assertIn(f"for php in {' '.join(matrix['php'])}; do", block)
        self.assertIn(f"for resolution in {' '.join(matrix['resolution'])}; do", block)

    def test_fails_and_names_the_job_when_its_log_key_differs(self):
        for job in host_keys(self.checkout):
            for change, rewrite in KEY_CHANGES.items():
                with self.subTest(job=job, change=change):
                    def change_saved(saved):
                        saved[job] = rewrite(saved[job])

                    _, result = self.run_with(change_saved=change_saved)
                    self.assertFailsFor(job, result)

    def test_fails_and_names_the_job_when_its_listed_key_differs(self):
        for job, key in host_keys(self.checkout).items():
            for change, rewrite in {
                "prefix": lambda ref, listed: (ref, listed.replace("Linux-composer-", "Linux-Composer-")),
                "ref": lambda ref, listed: ("refs/heads/Main", listed),
            }.items():
                with self.subTest(job=job, change=change):
                    def change_listed(listed):
                        return [rewrite(ref, item) if item == key else (ref, item) for ref, item in listed]

                    _, result = self.run_with(change_listed=change_listed)
                    self.assertFailsFor(job, result, key)


if __name__ == "__main__":
    main()
