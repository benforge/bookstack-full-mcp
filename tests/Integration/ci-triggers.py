"""Check which jobs of the workflows run for each GitHub event.

The model reads the `on` filters and the job `if` conditions of each workflow.
It knows only the filters and the expression forms that the workflows use now.
It fails on any other form, so that a new form gets its test first.
"""

import itertools
import json
import math
import os
import shutil
import re
import runpy
import subprocess
import tempfile
from dataclasses import dataclass, field
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from threading import Thread
from urllib.parse import parse_qs, urlsplit
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / ".github/workflows"
MAIN = "refs/heads/main"
CANDIDATE = "refs/heads/DEV-1-sample-change"
SOURCE_CHANGE = ("src/Mcp/Server.php",)
WORKFLOW_CHANGE = (".github/workflows/composer.yml",)
WATCHED_CHANGES = (WORKFLOW_CHANGE, (".github/dependabot.yml",), (".github/other",), (".github/actions/build/action.yml",))
DOCUMENTATION_CHANGE = ("README.md",)
# The changes outside the paths that the audit watches.
UNWATCHED_CHANGES = (SOURCE_CHANGE, DOCUMENTATION_CHANGE)
NIGHTLY = "23 2 * * *"
WATCH_CRON = "17 5 * * 2"
WATCH_PLAN = {"Find stable BookStack tags"}
WATCH = WATCH_PLAN | {"Compare BookStack v27.01"}
WEEKLY = "41 3 * * 1"

COMPOSER = {f"Composer harness (PHP 8.5, {resolution})" for resolution in ("locked", "lowest", "latest")}
HOST = {f"BookStack host (PHP {php}, locked)" for php in ("8.3", "8.4", "8.5")}
HOST_LATEST = {f"BookStack host (PHP {php}, latest)" for php in ("8.3", "8.4", "8.5")}
CONFORMANCE = {f"MCP conformance ({profile})" for profile in ("2025-06-18", "2025-11-25", "2026-07-28")}
# The nine required status checks of main, with their exact names.
BADGES = {"Calculate badges", "Publish badges"}
REQUIRED = COMPOSER | HOST | CONFORMANCE
RESOLUTIONS = ("locked", "lowest", "latest")
BATCHES = [batch["name"] for batch in json.loads((ROOT / "tests/Mutation/batches.json").read_text(encoding="utf-8"))["batches"]]
PLAN = {"Mutation batches of the run"}
CACHE_JOBS = {"composer.yml": "check", "bookstack.yml": "host", "conformance.yml": "conformance"}


def mutation_checks(batches):
    return {f"Mutation batch {batch} (PHP 8.5, {resolution})" for batch in batches for resolution in RESOLUTIONS}


# This check runs only when a change touches a watched path. It is not a required status check.
ZIZMOR = {"Security audit of the workflows and the Dependabot configuration"}
# The site check runs only when a change touches the site, the guide, the recorder of the demonstration films, whose
# test is in site/tests, or its workflow. It is not a required status check.
SITE = {"Build and test the documentation site"}
SITE_PATHS = ["site/**", "docs/guide/**", "scripts/demo/**", ".github/workflows/site.yml"]
SITE_CHANGES = (("site/index.md",), ("docs/guide/install.md",), ("scripts/demo/record.mjs",),
                (".github/workflows/site.yml",))
SITE_COMMANDS = ["npm ci", "npm audit", "npm run build", "npx playwright install --with-deps chromium",
                 "sudo apt-get update", "sudo apt-get install --yes --no-install-recommends ffmpeg ttyd", "npm test"]
# The checks that a Dependabot pull request must start for each npm folder of .github/dependabot.yml.
# badges.yml has no pull_request trigger: a change of /scripts/badges starts only the required checks.
NPM_CHECKS = {"/site": SITE, "/tests/Conformance": CONFORMANCE, "/scripts/badges": set()}
# The install of the pinned conformance suite from tests/Conformance/package-lock.json.
PINNED_INSTALL = "npm ci --ignore-scripts --no-audit --no-fund"
# The checks of CONTRIBUTING.md that need a host or a test environment, each as one command line of a step.
HOST_CHECKS = {
    "bash tests/Integration/architecture-harness.sh",
    "bash tests/Integration/http-harness.sh",
    "bash tests/Integration/script-analysis.sh",
    "bash tests/Integration/php-harness.sh",
    "bash tests/Integration/parallel-http.sh success",
    "bash tests/Integration/parallel-http.sh failure",
    "bash tests/Integration/run-installed.sh",
    "python3 -I tests/Integration/release-provenance.py",
    "bash tests/Integration/provision-worktree.sh",
}
LATEST = {"Select the latest official suite release"}
# The workflows of the required status checks, with their schedules.
SCHEDULES = {"bookstack.yml": [NIGHTLY], "composer.yml": [NIGHTLY], "conformance.yml": [WEEKLY]}

FILTERS = {"push": {"branches", "paths"}, "pull_request": {"paths"}, "workflow_dispatch": {"inputs"}}
FUNCTIONS = {"always()": True, "cancelled()": False, "failure()": False}
TOKEN = re.compile(r"\s*(?:(?P<string>'[^']*')|(?P<number>\d+)|(?P<operator>==|!=|&&|\|\||!|\(|\)|,)"
                   r"|(?P<call>case\(|fromJSON\()|(?P<function>[a-z]+\(\))|(?P<name>[A-Za-z_][\w-]*(?:\.[A-Za-z_][\w-]*)+))")
OPERATORS = {"==": "==", "!=": "!=", "&&": "and", "||": "or", "!": "not", "(": "(", ")": ")", ",": ","}
STEP_OUTPUT = re.compile(r"\bsteps\.([\w-]+)\.outputs\.([\w-]+)\b")
STATUS_FUNCTION = re.compile(r"\b(?:success|always|cancelled|failure)\(\)")


def case(*arguments):
    """Gives the value of the first true predicate, else the default, section case of
    https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#case
    """
    if len(arguments) < 3 or len(arguments) % 2 == 0:
        raise AssertionError("The model knows case() with predicate and value pairs and a default only.")
    for predicate, value in zip(arguments[0:-1:2], arguments[1:-1:2]):
        if not isinstance(predicate, bool):
            raise AssertionError(f"The model knows Boolean case() predicates only: {predicate!r}")
        if predicate:
            return value
    return arguments[-1]


class Text(str):
    """A string of an expression.

    GitHub ignores case when it compares strings, section Operators of
    https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#operators
    """

    def __eq__(self, other):
        return isinstance(other, str) and self.casefold() == other.casefold()

    def __ne__(self, other):
        return not self == other

    __hash__ = str.__hash__


@dataclass(frozen=True)
class Event:
    name: str
    ref: str = MAIN
    files: tuple = ()
    cron: str = ""
    inputs: dict = field(default_factory=dict)
    successful_workflows: tuple = ()
    tags: tuple = ("v27.01",)


def load(path):
    return yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)


def matches(patterns, value):
    """Matches a value with GitHub filter patterns. * stops at a slash and ** does not."""
    for pattern in patterns:
        if re.search(r"[?+\[\]!]", pattern):
            raise AssertionError(f"The model does not know this filter pattern: {pattern}")
        parts = re.split(r"(\*\*|\*)", pattern)
        regex = "".join(".*" if part == "**" else "[^/]*" if part == "*" else re.escape(part) for part in parts)
        if re.fullmatch(regex, value):
            return True
    return False


def triggered(workflow, event):
    events = workflow["on"]
    if event.name not in events:
        return False
    if event.name == "schedule":
        # A workflow can have several schedule events. Each event has one cron of the workflow.
        return any(entry["cron"] == event.cron for entry in events["schedule"] or [])
    filters = events[event.name] or {}
    unknown = set(filters) - FILTERS[event.name]
    if unknown:
        raise AssertionError(f"The model does not know these {event.name} filters: {sorted(unknown)}")
    if "branches" in filters:
        # A workflow with a branch filter and no tag filter does not run for a tag.
        branch = event.ref.removeprefix("refs/heads/")
        if branch == event.ref or not matches(filters["branches"], branch):
            return False
    return "paths" not in filters or any(matches(filters["paths"], path) for path in event.files)


def evaluate(expression, context, needs_ran):
    """Evaluates a GitHub expression with the operators that the workflows use."""
    expression = expression.strip()
    if expression.startswith("${{") and expression.endswith("}}"):
        expression = expression[3:-2]
    python, position = [], 0
    while expression[position:].strip():
        token = TOKEN.match(expression, position)
        if not token:
            raise AssertionError(f"The model does not know this expression: {expression[position:]}")
        position = token.end()
        kind, text = token.lastgroup, token.group(token.lastgroup)
        if kind == "string":
            python.append(f"Text({text[1:-1]!r})")
        elif kind in ("number", "call"):
            python.append(text)
        elif kind == "operator":
            # Python gives "not" a lower precedence than "!", so "!" must apply to one call or one group.
            if text == "!" and not re.match(r"\s*(?:[a-z]+\(\)|\()", expression[position:]):
                raise AssertionError(f"The model does not know this negation: {expression[position - 1:]}")
            python.append(OPERATORS[text])
        elif kind == "function":
            if text != "success()" and text not in FUNCTIONS:
                raise AssertionError(f"The model does not know this function: {text}")
            python.append(repr(all(needs_ran) if text == "success()" else FUNCTIONS[text]))
        else:
            if text not in context:
                raise AssertionError(f"The model does not know this context value: {text}")
            value = context[text]
            python.append(f"Text({value!r})" if isinstance(value, str) else repr(value))
    # The Python text holds only the literals, the Text strings, case(), fromJSON() and the operators of the token
    # table. fromJSON gives the JSON value of a string, section fromJSON of
    # https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#fromjson
    return eval(" ".join(python), {"__builtins__": {}, "Text": Text, "case": case, "fromJSON": json.loads})


def job_condition(job):
    """Gives the if condition of a job, with the default status check.

    A condition without a status check function also needs the success of the needed jobs, section
    Status check functions of
    https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#status-check-functions
    """
    condition = job.get("if", "success()").strip()
    if condition.startswith("${{") and condition.endswith("}}"):
        condition = condition[3:-2]
    return condition if STATUS_FUNCTION.search(condition) else f"success() && ({condition})"


def context_of(event, workflow):
    """Gives the context values. The inputs of a manual run have their defaults.

    The inputs context has the inputs of a manual run only, section inputs context of
    https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#inputs-context
    """
    declared = (workflow["on"].get("workflow_dispatch") or {}).get("inputs") or {}
    defaults = {name: spec.get("default") for name, spec in declared.items()}
    inputs = {**defaults, **event.inputs} if event.name == "workflow_dispatch" else {}
    return {"github.ref": event.ref, "github.event_name": event.name,
            **{f"inputs.{name}": inputs.get(name) for name in declared}}


def matrix_values(job, context):
    strategy = job.get("strategy", {})
    matrix = strategy.get("matrix", {})
    if set(matrix) & {"include", "exclude"}:
        raise AssertionError("The model does not know matrix include and exclude.")
    # A matrix value can be an expression, for example fromJSON of the output of a needed job.
    vectors = [evaluate(value, context, []) if isinstance(value, str) else value for value in matrix.values()]
    return [dict(zip(matrix, values)) for values in itertools.product(*vectors)]


def check_names(key, job, matrices):
    names = []
    for values in matrices:
        name = job.get("name", key)
        for variable, value in values.items():
            name = name.replace(f"${{{{ matrix.{variable} }}}}", value)
        names.append(name)
    return names


def job_environment(job, values):
    return {name: evaluate(value, values, []) if "${{" in value else value
            for name, value in job.get("env", {}).items()}


def running_jobs(workflow, event):
    """Returns the jobs that run, with their environment and time limit, for the event."""
    if not triggered(workflow, event):
        return {}
    context, ran, jobs = context_of(event, workflow), {}, {}
    for key, job in workflow["jobs"].items():
        needs = job.get("needs", [])
        needs = [needs] if isinstance(needs, str) else needs
        ran[key] = evaluate(job_condition(job), context, [ran[need] for need in needs])
        failed = False
        # The outputs of a job that did not run are empty.
        outputs = {name: None for name in job.get("outputs", {})}
        if ran[key]:
            matrices = matrix_values(job, context)
            contexts = [{**context, **{f"matrix.{k}": v for k, v in matrix.items()}} for matrix in matrices]
            envs = [job_environment(job, values) for values in contexts]
            timeout = job.get("timeout-minutes", "360")
            timeouts = [evaluate(timeout, values, []) if "${{" in timeout else int(timeout) for values in contexts]
            if outputs:
                [env] = envs
                try:
                    outputs = job_outputs(job, env, event, workflow.get("name"))
                except subprocess.CalledProcessError:
                    # A job whose output step fails fails. Its outputs stay empty.
                    failed = True
            jobs[key] = {"checks": check_names(key, job, matrices), "matrices": matrices, "envs": envs, "timeouts": timeouts,
                         "max-parallel": int(job.get("strategy", {}).get("max-parallel", 0)), "outputs": outputs}
        context[f"needs.{key}.result"] = "failure" if failed else "success" if ran[key] else "skipped"
        ran[key] = ran[key] and not failed
        context.update({f"needs.{key}.outputs.{name}": value for name, value in outputs.items()})
    return jobs


def workflows():
    return {path.name: load(path) for path in sorted(WORKFLOWS.glob("*.yml"))}


def checks(event):
    return {name for workflow in workflows().values()
            for key, job in running_jobs(workflow, event).items() if key != "previous"
            for name in job["checks"]}


def command_lines(step):
    """Gives the lines of a run step without indentation.

    The runner runs a step with bash -e, or with -eo pipefail for shell: bash, section defaults.run.shell of
    https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax
    Thus each of these lines is a command whose failure fails the step, and so the job.
    """
    if "shell" in step or "set +e" in step["run"] or "continue-on-error" in step:
        raise AssertionError(f"The model does not know this step: {step.get('name')}")
    return [line for line in step["run"].splitlines() if line and not line[0].isspace()]


def commands_by_check(event, commands):
    """Gives, for each check that runs for the event, the given commands that its steps run, in order."""
    found = {}
    for workflow in workflows().values():
        for key, job in running_jobs(workflow, event).items():
            steps = [step for step in workflow["jobs"][key]["steps"]
                     if "run" in step and set(step["run"].splitlines()) & set(commands)]
            for name, matrix, env in zip(job["checks"], job["matrices"], job["envs"], strict=True):
                values = {**context_of(event, workflow), "env.CACHE_ONLY": None,
                          **{f"env.{key}": value for key, value in env.items()},
                          **{f"matrix.{key}": value for key, value in matrix.items()}}
                found[name] = [line for step in steps if evaluate(step.get("if", "success()"), values, [])
                               for line in command_lines(step) if line in commands]
    return found


class CandidateBranchPush(TestCase):
    def test_runs_the_required_checks_without_the_audit_for_an_unwatched_change(self):
        for files in UNWATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", CANDIDATE, files)), REQUIRED)

    def test_runs_the_required_checks_and_the_audit_for_a_watched_change(self):
        for files in WATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", CANDIDATE, files)), REQUIRED | ZIZMOR)

    def test_runs_the_pinned_conformance_suite(self):
        jobs = running_jobs(workflows()["conformance.yml"], Event("push", CANDIDATE, SOURCE_CHANGE))
        self.assertEqual(list(jobs), ["conformance"])
        self.assertEqual(jobs["conformance"]["envs"][0]["SUITE_TRACK"], "pinned")

    def test_does_not_run_for_tags_and_other_branches(self):
        for ref in ("refs/tags/v0.2.0", "refs/heads/dependabot/composer/composer-1", "refs/heads/feature",
                    "refs/heads/DEV-1/nested", "refs/heads/release-DEV-1"):
            with self.subTest(ref=ref):
                self.assertEqual(checks(Event("push", ref, SOURCE_CHANGE)), set())


class MainPush(TestCase):
    def test_only_main_publishes_badges(self):
        self.assertEqual(checks(Event("schedule", MAIN, cron="37 * * * *")), BADGES)
        for ref in (CANDIDATE, "refs/heads/MAIN", "refs/tags/main"):
            self.assertEqual(checks(Event("workflow_dispatch", ref)) & BADGES, {"Calculate badges"})

    def test_runs_the_required_checks_without_the_audit_for_an_unwatched_change(self):
        for files in UNWATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", MAIN, files)), REQUIRED | BADGES)

    def test_runs_the_required_checks_and_the_audit_for_a_watched_change(self):
        for files in WATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", MAIN, files)), REQUIRED | BADGES | ZIZMOR)


class CacheOnlyPush(TestCase):
    def setUp(self):
        self.workflows = workflows()
        self.event = Event("push", MAIN, WORKFLOW_CHANGE,
                           successful_workflows=tuple(workflow["name"] for workflow in self.workflows.values()))

    def test_stops_after_the_primary_cache_lookup_on_a_hit(self):
        for filename, key in CACHE_JOBS.items():
            with self.subTest(workflow=filename):
                workflow = self.workflows[filename]
                job = workflow["jobs"][key]
                selected = cache_steps(workflow, key, self.event, "true")
                restore = next(index for index, step in enumerate(job["steps"]) if step.get("id") == "composer-restore")
                self.assertEqual(selected, job["steps"][:restore + 1])
                self.assertTrue(evaluate(selected[-1]["with"]["lookup-only"],
                                         {"env.CACHE_ONLY": "true"}, []))

    def test_installs_checks_and_saves_on_a_primary_cache_miss(self):
        for filename, key in CACHE_JOBS.items():
            with self.subTest(workflow=filename):
                workflow = self.workflows[filename]
                selected = cache_steps(workflow, key, self.event, "false")
                after_lookup = selected[next(i for i, step in enumerate(selected)
                                             if step.get("id") == "composer-restore") + 1:]
                self.assertEqual([step["name"] for step in after_lookup], [
                    "List the restored files of the Composer cache",
                    *{
                        "composer.yml": ["Install the locked BookStack host", "Install harness dependencies for the cache"],
                        "bookstack.yml": ["Install the development tools", "Set up PHP ${{ matrix.php }} for BookStack",
                                          "Fetch BookStack v26.12.1", "Install and check the host dependencies"],
                        "conformance.yml": ["Install the development tools", "Fetch BookStack v26.12.1",
                                            "Install and check the locked host dependencies"],
                    }[filename],
                    "Build the module for the Composer cache",
                    "Check the Composer cache of package archives",
                    "Compare the ref with main, with case",
                    "Save the Composer cache from main",
                ])
                build = after_lookup[-4]
                host = "$RUNNER_TEMP/bookstack" if filename == "composer.yml" else "$GITHUB_WORKSPACE/bookstack"
                directory = "." if filename == "composer.yml" else "bookstack-full-mcp"
                resolution = "${{ matrix.resolution }}" if filename == "bookstack.yml" else "locked"
                self.assertEqual(build.get("working-directory", "."), directory)
                self.assertEqual(build["env"]["COMPOSER_RESOLUTION"], resolution)
                self.assertEqual(build["run"].strip(),
                                 f'php scripts/build-module.php "{host}" "$RUNNER_TEMP/cache-module" "$COMPOSER_RESOLUTION"')
                self.assertEqual(after_lookup[-3]["run"].strip(),
                                 'scripts/check-composer-cache.sh "$COMPOSER_CACHE_FILES"')

    def test_does_not_run_the_audit_after_a_success_of_its_own_workflow(self):
        workflow = self.workflows["zizmor.yml"]
        self.assertNotIn("zizmor", running_jobs(workflow, self.event))
        event = Event("push", MAIN, WORKFLOW_CHANGE, successful_workflows=("Composer",))
        self.assertIn("zizmor", running_jobs(workflow, event))


class PreviousRunApi(TestCase):
    sha = "a" * 40
    success = {"event": "push", "id": 6, "head_sha": sha, "conclusion": "success"}

    def query(self, status, payload, event=Event("push")):
        requests = []

        class Api(BaseHTTPRequestHandler):
            def do_GET(self):
                requests.append((urlsplit(self.path), self.headers.get("Authorization")))
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(json.dumps(payload).encode())

            def log_message(self, *_):
                pass

        with HTTPServer(("127.0.0.1", 0), Api) as server:
            thread = Thread(target=server.serve_forever)
            thread.start()
            try:
                with tempfile.TemporaryDirectory(dir=os.environ.get("RUNNER_TEMP", ROOT)) as folder:
                    output = Path(folder) / "output"
                    result = subprocess.run(
                        ["bash", ROOT / "scripts/ci-previous-success.sh"], cwd=ROOT, timeout=15,
                        env={**os.environ, "GITHUB_API_URL": f"http://127.0.0.1:{server.server_port}",
                             "GITHUB_REPOSITORY": "owner/repository", "GITHUB_WORKFLOW_REF":
                             "owner/repository/.github/workflows/composer.yml@refs/heads/main",
                             "GITHUB_SHA": self.sha, "GITHUB_RUN_ID": "7", "GITHUB_OUTPUT": str(output),
                             "GITHUB_REF": event.ref, "GITHUB_EVENT_NAME": event.name, "GH_TOKEN": "fixture-token"},
                        capture_output=True, text=True,
                    )
                    self.assertEqual(result.returncode, 0, result.stderr)
                    self.assertEqual(len(requests), 1)
                    path, auth = requests[0]
                    self.assertEqual(path.path, "/repos/owner/repository/actions/workflows/composer.yml/runs")
                    self.assertEqual(parse_qs(path.query)["head_sha"], [self.sha])
                    self.assertEqual(parse_qs(path.query)["status"], ["success"])
                    self.assertEqual(auth, "Bearer fixture-token")
                    return output.read_text(), result.stderr
            finally:
                server.shutdown()
                thread.join()

    def test_reuses_only_push_and_pull_request_successes_for_the_same_sha(self):
        for event, expected in (("push", "true"), ("pull_request", "true"),
                                ("workflow_dispatch", "false"), ("schedule", "false")):
            with self.subTest(event=event):
                run = {**self.success, "event": event}
                self.assertEqual(self.query(200, {"workflow_runs": [run]})[0], f"reuse={expected}\n")

    def test_manual_mutation_reuses_only_a_successful_push_of_the_same_commit(self):
        event = Event("workflow_dispatch", CANDIDATE, inputs={"mutation": "all"})
        for changes, expected in (({}, "true"), ({"event": "pull_request"}, "false"),
                                  ({"event": "workflow_dispatch"}, "false"), ({"event": "schedule"}, "false"),
                                  ({"conclusion": "in_progress"}, "false"), ({"head_sha": "b" * 40}, "false")):
            with self.subTest(changes=changes):
                payload = {"workflow_runs": [{**self.success, **changes}]}
                self.assertEqual(self.query(200, payload, event)[0], f"reuse={expected}\n")

    def test_rejects_an_empty_result(self):
        self.assertEqual(self.query(200, {"workflow_runs": []})[0], "reuse=false\n")

    def test_rejects_a_failed_run_a_different_sha_and_the_current_run(self):
        for run in ({**self.success, "conclusion": "failure"}, {**self.success, "head_sha": "b" * 40},
                    {**self.success, "id": 7}):
            with self.subTest(run=run):
                self.assertEqual(self.query(200, {"workflow_runs": [run]})[0], "reuse=false\n")

    def test_runs_all_checks_on_an_api_error(self):
        output, stderr = self.query(503, {"message": "Service unavailable"})
        self.assertEqual(output, "reuse=false\n")
        self.assertIn("::warning::", stderr)


class PullRequest(TestCase):
    def test_runs_the_audit_only_for_changes_under_github(self):
        for files in UNWATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("pull_request", "refs/pull/1/merge", files)), REQUIRED)
        for files in WATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("pull_request", "refs/pull/1/merge", files)), REQUIRED | ZIZMOR)


class RequiredWorkflowEvents(TestCase):
    def test_push_and_pull_request_have_no_path_filter(self):
        for name in SCHEDULES:
            events = workflows()[name]["on"]
            with self.subTest(workflow=name):
                self.assertEqual(events["push"], {"branches": ["main", "DEV-*"]})
                self.assertEqual(events["pull_request"], "")

    def test_runs_on_its_schedules_only(self):
        schedules = {name: [entry["cron"] for entry in workflow["on"].get("schedule", [])]
                     for name, workflow in workflows().items()}
        self.assertEqual({name: crons for name, crons in schedules.items() if crons},
                         {**SCHEDULES, "badges.yml": ["37 * * * *"], "bookstack-watch.yml": [WATCH_CRON]})


class Audit(TestCase):
    def test_integration_and_both_events_watch_the_entire_github_tree(self):
        # The integration command removes its token from the environment.
        if "GH_TOKEN" in os.environ:
            self.addCleanup(os.environ.update, GH_TOKEN=os.environ["GH_TOKEN"])
        watched = runpy.run_path(str(ROOT / "scripts/integrate.py"))["WATCHED"]
        self.assertEqual(watched, [".github/**"])
        events = workflows()["zizmor.yml"]["on"]
        self.assertEqual(events["pull_request"], {"paths": watched})
        self.assertEqual(events["push"], {"branches": ["main", "DEV-*"], "paths": watched})


# A push to main without a previous success runs all the checks, as a push to a candidate branch or a pull request.
FULL_RUNS = (Event("push", CANDIDATE, SOURCE_CHANGE), Event("push", MAIN, SOURCE_CHANGE),
             Event("pull_request", "refs/pull/1/merge", SOURCE_CHANGE))


class HostChecks(TestCase):
    """Required jobs cover the host checks except the audit of the latest BookStack lock."""

    def test_only_latest_host_jobs_audit_the_bookstack_lock(self):
        audit = "composer audit --locked --no-dev --no-interaction"
        for event in (*FULL_RUNS, Event("schedule", cron=NIGHTLY), Event("workflow_dispatch", CANDIDATE)):
            with self.subTest(event=event):
                found = commands_by_check(event, {audit})
                expected = set() if event in FULL_RUNS else HOST_LATEST
                self.assertEqual({name for name, lines in found.items() if lines}, expected)

    def test_runs_each_check_in_a_required_job(self):
        for event in FULL_RUNS:
            with self.subTest(event=event):
                found = commands_by_check(event, HOST_CHECKS)
                self.assertEqual({line for name in REQUIRED for line in found.get(name, [])}, HOST_CHECKS)
                self.assertEqual({line for name, lines in found.items() if name not in REQUIRED for line in lines}, set())

    def test_reuses_a_previous_success_on_main(self):
        event = Event("push", MAIN, SOURCE_CHANGE,
                      successful_workflows=tuple(workflow["name"] for workflow in workflows().values()))
        self.assertEqual({line for lines in commands_by_check(event, HOST_CHECKS).values() for line in lines}, set())


class Site(TestCase):
    """A change of the site or the guide installs, audits, builds and tests the site. It is not a required check."""

    def test_push_and_pull_request_watch_the_same_paths(self):
        events = workflows()["site.yml"]["on"]
        self.assertEqual(events["pull_request"], {"paths": SITE_PATHS})
        self.assertEqual(events["push"], {"branches": ["main", "DEV-*"], "paths": SITE_PATHS})

    def test_runs_the_site_check_for_a_change_of_the_site_or_the_guide(self):
        for files in SITE_CHANGES:
            for event in (Event("push", CANDIDATE, files), Event("push", MAIN, files),
                          Event("pull_request", "refs/pull/1/merge", files)):
                with self.subTest(event=event):
                    expected = REQUIRED | SITE | (ZIZMOR if files[0].startswith(".github/") else set())
                    self.assertEqual(checks(event), expected | (BADGES if event.ref == MAIN else set()))

                    found = commands_by_check(event, SITE_COMMANDS)
                    self.assertEqual(found[next(iter(SITE))], SITE_COMMANDS)

    def test_playwright_uses_the_site_built_by_the_job(self):
        steps = workflows()["site.yml"]["jobs"]["site"]["steps"]
        test = next(step for step in steps if step.get("run") == "npm test")
        self.assertEqual(test.get("env", {}).get("SITE_BUILT"), "true")

    def test_runs_site_commands_in_the_site_directory(self):
        job = workflows()["site.yml"]["jobs"]["site"]
        self.assertEqual(job.get("defaults"), {"run": {"working-directory": "site"}})
        self.assertFalse([step for step in job["steps"] if "working-directory" in step])

    def test_reuses_a_previous_success_on_main(self):
        event = Event("push", MAIN, SITE_CHANGES[0], successful_workflows=(workflows()["site.yml"]["name"],))
        self.assertEqual(checks(event), REQUIRED | BADGES)
        self.assertIn("site", running_jobs(workflows()["site.yml"], Event("push", MAIN, SITE_CHANGES[0])))


def npm_update_folders():
    updates = load(ROOT / ".github/dependabot.yml")["updates"]
    return {update["directory"] for update in updates if update["package-ecosystem"] == "npm"}


class DependabotPullRequest(TestCase):
    """A Dependabot pull request changes the package.json file of a folder, its lock file, or both."""

    def changes(self, folder):
        files = tuple(f"{folder.lstrip('/')}/{name}" for name in ("package.json", "package-lock.json"))
        return [files[:1], files[1:], files]

    def test_each_npm_folder_starts_the_checks_of_its_packages(self):
        self.assertEqual(npm_update_folders(), set(NPM_CHECKS))
        for folder, expected in NPM_CHECKS.items():
            for files in self.changes(folder):
                with self.subTest(files=files):
                    self.assertEqual(checks(Event("pull_request", "refs/pull/1/merge", files)), REQUIRED | expected)

    def test_installs_the_pinned_suite_from_the_changed_lock(self):
        workflow = workflows()["conformance.yml"]
        steps = workflow["jobs"]["conformance"]["steps"]
        checkout = next(step for step in steps if step.get("uses", "").startswith("actions/checkout@"))
        install = next(step for step in steps if PINNED_INSTALL in step.get("run", "").splitlines())
        self.assertEqual(install["working-directory"], f"{checkout['with']['path']}/tests/Conformance")
        for files in self.changes("/tests/Conformance"):
            event = Event("pull_request", "refs/pull/1/merge", files)
            with self.subTest(files=files):
                jobs = running_jobs(workflow, event)
                self.assertIn("conformance", jobs)
                self.assertEqual([env["SUITE_TRACK"] for env in jobs["conformance"]["envs"]], ["pinned"] * len(CONFORMANCE))
                found = commands_by_check(event, [PINNED_INSTALL])
                self.assertEqual({name: found[name] for name in CONFORMANCE}, dict.fromkeys(CONFORMANCE, [PINNED_INSTALL]))


class Schedule(TestCase):
    def test_watch_runs_weekly_and_manually_only(self):
        workflow = workflows()["bookstack-watch.yml"]
        self.assertEqual(set(workflow["on"]), {"schedule", "workflow_dispatch"})
        tag = workflow["on"]["workflow_dispatch"]["inputs"]["tag"]
        self.assertEqual(tag["type"], "string")
        self.assertEqual(tag["required"], "false")
        step = next(s for s in workflow["jobs"]["discover"]["steps"] if s.get("id") == "list")
        self.assertEqual(step["env"]["TAG"], "${{ inputs.tag }}")
        self.assertEqual(step["run"], "python3 scripts/bookstack-watch.py tags")
        self.assertEqual(checks(Event("schedule", cron=WATCH_CRON)), WATCH)
        self.assertEqual(checks(Event("schedule", cron=WATCH_CRON, tags=())), WATCH_PLAN)
        self.assertEqual(checks(Event("schedule", cron=WATCH_CRON, tags=("v27.01", "v27.02"))),
                         WATCH | {"Compare BookStack v27.02"})

    def test_runs_the_composer_and_host_matrices_and_all_the_mutation_batches_each_night(self):
        self.assertEqual(checks(Event("schedule", cron=NIGHTLY)), COMPOSER | HOST | HOST_LATEST | PLAN | mutation_checks(BATCHES))

    def test_runs_the_latest_suite_each_week(self):
        jobs = running_jobs(workflows()["conformance.yml"], Event("schedule", cron=WEEKLY))
        self.assertEqual(list(jobs), ["latest", "conformance"])
        self.assertEqual(jobs["conformance"]["envs"][0]["SUITE_TRACK"], "latest")
        self.assertEqual(checks(Event("schedule", cron=WEEKLY)), CONFORMANCE | LATEST)


class ManualRun(TestCase):
    def test_runs_the_pinned_suite_on_any_branch(self):
        for ref in (MAIN, CANDIDATE):
            with self.subTest(ref=ref):
                self.assertEqual(checks(Event("workflow_dispatch", ref)), REQUIRED | HOST_LATEST | WATCH | (BADGES if ref == MAIN else {"Calculate badges"}))

    def test_selects_the_latest_suite_on_main_only(self):
        conformance = workflows()["conformance.yml"]
        latest = Event("workflow_dispatch", MAIN, inputs={"suite": "latest"})
        jobs = running_jobs(conformance, latest)
        self.assertEqual(list(jobs), ["latest", "conformance"])
        self.assertEqual(jobs["conformance"]["envs"][0]["SUITE_TRACK"], "latest")
        self.assertEqual(running_jobs(conformance, Event("workflow_dispatch", CANDIDATE, inputs={"suite": "latest"})), {})


def step_outputs(job, condition, event, env=None):
    """Runs the steps whose outputs the condition reads, as the runner does, and gives these outputs.

    The runner runs a step without shell as bash -e {0} in the checkout, section defaults.run.shell of
    https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax
    The step gets the job environment.
    """
    outputs = {}
    for step_id, name in STEP_OUTPUT.findall(condition):
        # A step output that the step did not set is null.
        outputs[f"steps.{step_id}.outputs.{name}"] = None
    for step_id in {step_id for step_id, _ in STEP_OUTPUT.findall(condition)}:
        step = next(step for step in job["steps"] if step.get("id") == step_id)
        if set(step) - {"name", "id", "run", "if"}:
            raise AssertionError(f"The model does not know this step: {step}")
        step_env = {} if env is None else env
        with tempfile.TemporaryDirectory() as folder:
            script, output = Path(folder) / "step.sh", Path(folder) / "output"
            script.write_text(step["run"], encoding="utf-8")
            output.touch()
            environment = {**step_env, "PATH": os.environ["PATH"], "GITHUB_REF": event.ref,
                           "GITHUB_EVENT_NAME": event.name, "GITHUB_OUTPUT": str(output)}
            subprocess.run(["bash", "-e", str(script)], cwd=ROOT, env=environment, check=True,
                           capture_output=True, text=True)
            for line in output.read_text(encoding="utf-8").splitlines():
                name, value = line.split("=", 1)
                outputs[f"steps.{step_id}.outputs.{name}"] = value
    return outputs


def job_outputs(job, env, event, workflow_name):
    """Runs the steps that give the outputs of a job, and gives these outputs.

    A job output is the output of one of its steps, section jobs.<job_id>.outputs of
    https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax
    """
    outputs = {}
    for name, value in job.get("outputs", {}).items():
        match = re.fullmatch(r"\$\{\{ (steps\.[\w-]+\.outputs\.\w+) \}\}", value)
        if not match:
            raise AssertionError(f"The model knows job outputs from one step output only: {value}")
        step = next(step for step in job["steps"] if step.get("id") == match[1].split(".")[1])
        if step["run"].strip() == "python3 scripts/bookstack-watch.py tags":
            outputs[name] = json.dumps(event.tags)
        elif step["run"].strip() == "bash scripts/ci-previous-success.sh":
            outputs[name] = "true" if workflow_name in event.successful_workflows else "false"
        else:
            outputs[name] = step_outputs(job, value, event, {k: v for k, v in env.items() if isinstance(v, str)})[match[1]]
    return outputs


def cache_steps(workflow, key, event, hit):
    """Gives the steps after a successful lookup, with PHP 8.5 and a resolution available on push."""
    job = workflow["jobs"][key]
    run = running_jobs(workflow, event)[key]
    resolution = "locked" if key == "host" else "latest"
    env = next(env for matrix, env in zip(run["matrices"], run["envs"], strict=True)
               if matrix.get("resolution", resolution) == resolution)
    context = {**context_of(event, workflow), **{f"env.{name}": val for name, val in env.items()},
               "env.CACHE_ONLY": env.get("CACHE_ONLY", ""),
               "steps.composer-restore.outputs.cache-hit": hit, "steps.main-ref.outputs.exact": "true",
               "matrix.resolution": resolution, "matrix.php": "8.5"}
    return [step for step in job["steps"] if evaluate(step.get("if", "success()"), context, [])]


def save_runs(workflow, job, event):
    """Tells whether the save step of the Composer cache runs, after the success of the steps before it."""
    step = next(step for step in job["steps"] if step.get("uses", "").startswith("actions/cache/save@"))
    condition = step.get("if", "success()")
    context = {**context_of(event, workflow), **step_outputs(job, "steps.main-ref.outputs.exact", event),
               "env.CACHE_ONLY": "", "steps.composer-restore.outputs.cache-hit": ""}
    return evaluate(condition, context, [])


def save_jobs():
    return {f"{name} {key}": (workflow, job) for name, workflow in workflows().items()
            for key, job in workflow["jobs"].items()
            if any(step.get("uses", "").startswith("actions/cache/save@") for step in job["steps"])}


class ComposerCacheSave(TestCase):
    """Only a trusted run on main writes the Composer cache. The other runs only read it."""

    def saves(self, event):
        """Gives the jobs that run for the event and whether their save step runs."""
        result = {}
        for name, workflow in workflows().items():
            for key in running_jobs(workflow, event):
                job = workflow["jobs"][key]
                if any(step.get("uses", "").startswith("actions/cache/save@") for step in job["steps"]):
                    result[f"{name} {key}"] = save_runs(workflow, job, event)
        return result

    def test_each_composer_job_has_a_save_step(self):
        self.assertEqual(set(self.saves(Event("push", MAIN, SOURCE_CHANGE))),
                         {"bookstack.yml host", "composer.yml check", "conformance.yml conformance"})

    def test_saves_on_main_for_a_push_a_schedule_and_a_manual_run(self):
        events = (Event("push", MAIN, SOURCE_CHANGE), Event("schedule", MAIN, cron=NIGHTLY),
                  Event("schedule", MAIN, cron=WEEKLY), Event("workflow_dispatch", MAIN),
                  Event("workflow_dispatch", MAIN, inputs={"suite": "latest"}))
        for event in events:
            with self.subTest(event=event):
                saves = self.saves(event)
                self.assertTrue(saves)
                self.assertEqual(set(saves.values()), {True})

    def test_does_not_save_for_a_pull_request_or_a_candidate_branch(self):
        events = (Event("pull_request", "refs/pull/1/merge", SOURCE_CHANGE),
                  Event("pull_request", MAIN, SOURCE_CHANGE),
                  Event("push", CANDIDATE, SOURCE_CHANGE), Event("workflow_dispatch", CANDIDATE))
        for event in events:
            with self.subTest(event=event):
                saves = self.saves(event)
                self.assertEqual(len(saves), 3)
                self.assertEqual(set(saves.values()), {False})

    def test_does_not_save_for_main_with_another_case(self):
        # The save condition refuses these refs even when a branch filter lets the run start.
        self.assertEqual(len(save_jobs()), 3)
        for ref in ("refs/heads/Main", "refs/heads/MAIN"):
            for name in ("push", "workflow_dispatch"):
                event = Event(name, ref, SOURCE_CHANGE)
                for job_name, (workflow, job) in save_jobs().items():
                    with self.subTest(ref=ref, event=name, job=job_name):
                        self.assertFalse(save_runs(workflow, job, event))


class CommitPolicy(TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.repo = Path(folder.name)
        self.git("init", "-q", "-b", "main")
        self.base = self.commit("docs: historical DEV-1")
        self.git("update-ref", "refs/remotes/origin/main", self.base)
        self.git("switch", "-qc", "candidate")

    def git(self, *args, **identity):
        env = {"PATH": os.environ["PATH"], "GIT_CONFIG_GLOBAL": os.devnull,
               "GIT_AUTHOR_NAME": "benforge", "GIT_COMMITTER_NAME": "benforge",
               "GIT_AUTHOR_EMAIL": "101741234+benforge@users.noreply.github.com",
               "GIT_COMMITTER_EMAIL": "101741234+benforge@users.noreply.github.com"}
        return subprocess.check_output(["git", *args], cwd=self.repo, env=env | identity, text=True).strip()

    def commit(self, message, **identity):
        self.git("commit", "-q", "--allow-empty", "-m", message, **identity)
        return self.git("rev-parse", "HEAD")

    def check_event(self, name, **payload):
        path = self.repo / "event.json"
        path.write_text(json.dumps({"repository": {"default_branch": "main"}, **payload}), encoding="utf-8")
        env = {"PATH": os.environ["PATH"], "GITHUB_EVENT_NAME": name, "GITHUB_EVENT_PATH": str(path),
               "GIT_CONFIG_GLOBAL": os.devnull}
        return subprocess.run(["python3", ROOT / "scripts/check-commits.py"], cwd=self.repo,
                              env=env, text=True, capture_output=True)

    def push(self, before, after, ref=CANDIDATE):
        return self.check_event("push", before=before, after=after, ref=ref)

    def rejected(self, result, sha, reason):
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn(self.git("rev-parse", "--short", sha), result.stderr)
        self.assertIn(reason, result.stderr)
        self.assertNotIn(self.git("rev-parse", "--short", self.base), result.stderr)

    def test_reports_an_unreadable_range_without_a_traceback(self):
        missing = "a" * 40
        result = self.push(missing, self.commit("fix: update input"), MAIN)
        self.assertNotEqual(0, result.returncode)
        self.assertNotIn("Traceback", result.stderr)
        self.assertIn("Cannot read commit range", result.stderr)
        self.assertIn(missing, result.stderr)

    def test_accepts_clean_messages_and_word_fragments(self):
        clean = self.commit("refactor: use UTF-8 for DEVELOPMENT")
        head = self.commit("test: check XDEV-2 DEV-3x FACTOR paperclips and Co-Authored-By in prose")
        for before, after in ((self.base, clean), ("0" * 40, head)):
            with self.subTest(before=before):
                result = self.push(before, after)
                self.assertEqual(result.returncode, 0, result.stderr)

    def test_rejects_each_term_in_the_subject_body_or_trailers(self):
        for term in ("DEV-83", "pAPerClip", "CTO", "Dev Claude", "Dev Codex", "Auditeur Claude", "Auditeur Codex",
                     "Co-Authored-By", "Co-authored-by"):
            with self.subTest(term=term):
                before = self.git("rev-parse", "HEAD")
                message = f"fix: handle ({term})"
                if term == "DEV-83":
                    message = f"fix: check the build\n\nThe build of {term} failed."
                if term.startswith("Co-"):
                    message = f"fix: handle input\n\n{term}: Example <test@example.org>"
                head = self.commit(message)
                self.rejected(self.push(before, head, MAIN), head, term)

    def test_rejects_agent_names_across_line_breaks(self):
        for role, name in itertools.product(("Dev", "Auditeur"), ("Claude", "Codex")):
            with self.subTest(role=role, name=name):
                before = self.git("rev-parse", "HEAD")
                head = self.commit(f"fix: handle input\n\nChecked by {role}\n{name}.")
                self.rejected(self.push(before, head, MAIN), head, f"{role} {name}")

    def test_underscores_separate_terms(self):
        for term in ("DEV-83", "paperclip", "CTO", "Dev Claude"):
            for value in (f"{term}_finish", f"start_{term}"):
                with self.subTest(value=value):
                    before = self.git("rev-parse", "HEAD")
                    head = self.commit(f"fix: use {value}")
                    self.rejected(self.push(before, head, MAIN), head, term)

    def test_rejects_coauthors_anywhere_without_logging_their_details(self):
        key = "cO-AuThOrEd-BY"
        line = f"{key}: Example <test@example.org>"
        for message in (line, f"{key}: Dev Claude <paperclip@example.org>", f"fix: handle input\n\n{line}\nMore text."):
            with self.subTest(message=message):
                before = self.git("rev-parse", "HEAD")
                head = self.commit(message)
                result = self.push(before, head, MAIN)
                self.rejected(result, head, key)
                self.assertNotIn("Example", result.stdout + result.stderr)
                self.assertNotIn("test@example.org", result.stdout + result.stderr)
                self.assertNotIn("Dev Claude", result.stdout + result.stderr)
                self.assertNotIn("paperclip", result.stdout + result.stderr)

    def test_checks_both_identity_fields_for_each_role(self):
        for role in ("author", "committer"):
            for field, value in (("NAME", "other"), ("EMAIL", "test@example.org")):
                with self.subTest(role=role, field=field):
                    before = self.git("rev-parse", "HEAD")
                    head = self.commit("fix: handle input", **{f"GIT_{role.upper()}_{field}": value})
                    self.rejected(self.push(before, head, MAIN), head, role)

    def test_checks_the_whole_branch_but_limits_main_and_pull_requests_to_their_range(self):
        bad = self.commit("fix: DEV-4")
        head = self.commit("fix: handle input")
        self.commit("fix: DEV-5")
        self.rejected(self.push("0" * 40, head), bad, "DEV-4")
        self.rejected(self.push(bad, head), bad, "DEV-4")
        result = self.push(bad, head, MAIN)
        self.assertEqual(result.returncode, 0, result.stderr)
        for base in (self.base, bad):
            result = self.check_event("pull_request", pull_request={"base": {"sha": base}, "head": {"sha": head}})
            if base == bad:
                self.assertEqual(result.returncode, 0, result.stderr)
            else:
                self.rejected(result, bad, "DEV-4")

    def test_accepts_a_force_push_when_the_clone_lacks_the_replaced_commit(self):
        bad = self.git("commit-tree", "HEAD^{tree}", "-p", self.base, "-m", "fix: DEV-4")
        head = self.commit("fix: handle input")
        self.git("clone", "-q", "--no-local", ".", "checkout")
        self.repo = self.repo / "checkout"
        with self.assertRaises(subprocess.CalledProcessError):
            self.git("rev-parse", "--verify", "--quiet", bad + "^{commit}")
        result = self.push(bad, head)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_excludes_main_history_on_candidates_but_checks_a_push_to_main(self):
        before = self.commit("test: start the branch")
        self.git("switch", "-q", "main")
        bad = self.commit("fix: DEV-6")
        self.git("update-ref", "refs/remotes/origin/main", bad)
        self.rejected(self.push(self.base, bad, MAIN), bad, "DEV-6")
        self.git("switch", "-q", "candidate")
        self.git("merge", "-q", "main", "-m", "chore: merge main")
        result = self.push(before, self.git("rev-parse", "HEAD"))
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_missing_history_on_main_fails_the_check(self):
        result = self.push("a" * 40, self.base, MAIN)
        self.assertIn("a" * 40, result.stderr)
        self.assertNotEqual(result.returncode, 0)


class CommitWorkflow(TestCase):
    def test_locked_harness_checks_the_range_with_full_history_unless_reused(self):
        workflow = workflows()["composer.yml"]
        steps = workflow["jobs"]["check"]["steps"]
        checks = [step for step in steps if step.get("run", "").strip() == "python3 scripts/check-commits.py"]
        self.assertEqual(len(checks), 1)
        check = checks[0]
        self.assertNotIn("continue-on-error", check)
        checkout = steps[0]
        self.assertTrue(checkout["uses"].startswith("actions/checkout@"))
        self.assertNotIn("if", checkout)
        for event, expected in (
            (Event("push", CANDIDATE), True),
            (Event("pull_request", "refs/pull/1/merge"), True),
            (Event("push", MAIN), True),
            (Event("push", MAIN, successful_workflows=(workflow["name"],)), False),
            (Event("schedule", cron=NIGHTLY), False),
            (Event("workflow_dispatch"), False),
        ):
            with self.subTest(event=event):
                job = running_jobs(workflow, event)["check"]
                self.assertIn("Composer harness (PHP 8.5, locked)", job["checks"])
                depth = checkout["with"].get("fetch-depth", "1")
                for matrix, env in zip(job["matrices"], job["envs"], strict=True):
                    resolution = matrix["resolution"]
                    enabled = expected and resolution == "locked"
                    context = {**context_of(event, workflow), "matrix.resolution": resolution,
                               **{f"env.{key}": value for key, value in env.items()}}
                    self.assertEqual(evaluate(check.get("if", "success()"), context, []), enabled)
                    self.assertEqual(evaluate(depth, context, []), 0 if enabled else 1)

    def test_checkout_and_commit_check_share_one_job_flag(self):
        job = workflows()["composer.yml"]["jobs"]["check"]
        check = next(step for step in job["steps"] if step.get("run") == "python3 scripts/check-commits.py")
        self.assertIn("CHECK_COMMITS", job["env"])
        for flag, enabled in (("true", True), ("false", False)):
            context = {"env.CHECK_COMMITS": flag}
            self.assertEqual(evaluate(check["if"], context, []), enabled)
            self.assertEqual(evaluate(job["steps"][0]["with"]["fetch-depth"], context, []), 0 if enabled else 1)


class RequiredChecks(TestCase):
    def test_no_run_cancels_another_run_or_tolerates_a_failure(self):
        for name, workflow in workflows().items():
            with self.subTest(workflow=name):
                self.assertNotIn("concurrency", workflow)
            for key, job in workflow["jobs"].items():
                with self.subTest(workflow=name, job=key):
                    self.assertNotIn("concurrency", job)
                    self.assertNotIn("continue-on-error", job)
                    # A matrix cancels its other jobs after a failure, unless fail-fast is false.
                    if "strategy" in job:
                        self.assertEqual(job["strategy"].get("fail-fast"), "false")

    def test_each_required_check_has_one_job(self):
        self.assertEqual(len(REQUIRED), 9)
        # The context of the nightly run gives the matrix of all the mutation batches.
        nightly = running_jobs(workflows()["composer.yml"], Event("schedule", cron=NIGHTLY))
        context = {"github.event_name": "schedule", "needs.discover.outputs.tags": json.dumps(["v27.01"]),
                   "needs.batches.outputs.batches": nightly["batches"]["outputs"]["batches"]}
        names = [name for workflow in workflows().values() for key, job in workflow["jobs"].items()
                 if key != "previous" for name in check_names(key, job, matrix_values(job, context))]
        self.assertEqual(sorted(set(names) - LATEST), sorted(BADGES | REQUIRED | HOST_LATEST | WATCH | ZIZMOR | SITE | PLAN | mutation_checks(BATCHES)))
        self.assertEqual(len(names), len(set(names)))


def composer_job(event):
    return running_jobs(workflows()["composer.yml"], event)["check"]


def plan_step(env, root=ROOT):
    """Runs scripts/ci-mutation.sh as the manifest check job does, and gives its result and its outputs."""
    with tempfile.TemporaryDirectory() as folder:
        output = Path(folder) / "output"
        output.touch()
        environment = {"PATH": os.environ["PATH"], "GITHUB_OUTPUT": str(output), **env}
        result = subprocess.run(["bash", "-e", "scripts/ci-mutation.sh"], cwd=root, env=environment,
                                capture_output=True, text=True, check=False)
        return result, output.read_text(encoding="utf-8")


# Longest mutation batches in seconds. See scripts/check-mutation.sh for the runs.
SINGLE_CPU_SECONDS = 1067
DEFAULT_BATCH_SECONDS = 431
BATCH_SECONDS = {"rights-module": 614, "rights-routing": 527}

# Reference durations in minutes. See the workflow files for sources.
# The longest duration in seconds of each BookStack host job, over the 7 successful runs 52084632704, 52270577161,
# 52425716323, 52437120516, 52493618139, 52579513200 and 52637094509. Each key is the PHP version and the resolution.
HOST_SECONDS = {("8.3", "locked"): 580, ("8.3", "latest"): 560, ("8.4", "locked"): 912,
                ("8.4", "latest"): 687, ("8.5", "locked"): 1143, ("8.5", "latest"): 552}
# The mutation estimate uses the 8 minutes of a Composer job until its first batch, then its batch:
# the longest batch, oauth-authorize, takes 1067 seconds with 1 CPU. The manifest estimate uses
# 11 seconds for setup, checkout and setup-php in a Composer job. CONTRIBUTING.md, section Time limits of
# both HTTP modes, gives the source of the Composer harness job duration.
COMPOSER_MINUTES = 18 + 4 / 60
MUTATION_MINUTES = 8 + SINGLE_CPU_SECONDS / 60
PLAN_MINUTES = 11 / 60
NO_BATCH_EVENTS = (Event("push", CANDIDATE, SOURCE_CHANGE), Event("push", MAIN, SOURCE_CHANGE),
                   Event("pull_request", "refs/pull/1/merge", SOURCE_CHANGE),
                   Event("workflow_dispatch", CANDIDATE), Event("workflow_dispatch", MAIN))
# The jobs of a GitHub Free account that run at the same time on standard runners, section Job
# concurrency limits for GitHub-hosted runners of
# https://docs.github.com/en/actions/reference/limits#job-concurrency-limits-for-github-hosted-runners
ACCOUNT_JOBS = 20


class ComposerMutation(TestCase):
    """The mutation batches run in their own jobs, each night and on request only."""

    def test_only_a_previous_push_success_skips_the_manual_mutation_harness(self):
        workflow = workflows()["composer.yml"]
        for ref, batch, success in itertools.product((CANDIDATE, MAIN), ("all", "oauth-schema"), (False, True)):
            with self.subTest(ref=ref, batch=batch, success=success):
                event = Event("workflow_dispatch", ref, inputs={"mutation": batch},
                              successful_workflows=("Composer",) if success else ())
                jobs = running_jobs(workflow, event)
                self.assertIn("previous", jobs)
                self.assertEqual("check" in jobs, not success)
                if not success:
                    self.assertEqual(set(jobs["check"]["checks"]), COMPOSER)
                expected = BATCHES if batch == "all" else [batch]
                self.assertEqual(set(jobs["mutation"]["checks"]), mutation_checks(expected))

    def test_mysql_uses_only_direct_dependencies_for_each_mutation_run(self):
        workflow = workflows()["composer.yml"]
        job = workflow["jobs"]["mutation"]
        needs = job["needs"]
        needs = [needs] if isinstance(needs, str) else needs
        image = job["services"]["mysql"]["image"]
        for event in (Event("schedule", cron=NIGHTLY),
                      Event("workflow_dispatch", CANDIDATE, inputs={"mutation": "all"}),
                      Event("workflow_dispatch", MAIN, inputs={"mutation": "all"}, successful_workflows=("Composer",))):
            with self.subTest(event=event):
                jobs = running_jobs(workflow, event)
                self.assertIn("mutation", jobs)
                context = {f"needs.{key}.outputs.{name}": jobs.get(key, {}).get("outputs", {}).get(name)
                           for key in needs for name in workflow["jobs"][key].get("outputs", {})}
                self.assertTrue(evaluate(image, {**context_of(event, workflow), **context}, []).startswith("mysql:"))

    def test_runs_no_mutation_job_for_a_push_a_pull_request_or_a_manual_run_without_batches(self):
        for event in NO_BATCH_EVENTS:
            with self.subTest(event=event):
                expected = ["previous", "check"] if event.name == "push" and event.ref == MAIN else ["check"]
                self.assertEqual(list(running_jobs(workflows()["composer.yml"], event)), expected)

    def test_runs_no_batch_in_the_harness_jobs(self):
        for event in (*NO_BATCH_EVENTS, Event("schedule", cron=NIGHTLY),
                      Event("workflow_dispatch", CANDIDATE, inputs={"mutation": "all"})):
            with self.subTest(event=event):
                self.assertNotIn("MUTATION_BATCHES", composer_job(event)["envs"][0])

    def test_runs_one_job_for_each_batch_and_resolution_each_night(self):
        jobs = running_jobs(workflows()["composer.yml"], Event("schedule", cron=NIGHTLY))
        self.assertEqual(set(jobs), {"check", "batches", "mutation"})
        self.assertEqual(json.loads(jobs["batches"]["outputs"]["batches"]), BATCHES)
        self.assertEqual(set(jobs["mutation"]["checks"]), mutation_checks(BATCHES))
        self.assertEqual(len(jobs["mutation"]["checks"]), 3 * len(BATCHES))

    def test_runs_the_batches_of_the_manual_input(self):
        cases = {"all": BATCHES, "oauth-schema": ["oauth-schema"],
                 "oauth-schema rights-routing": ["oauth-schema", "rights-routing"],
                 "oauth-schema oauth-schema rights-routing": ["oauth-schema", "rights-routing"]}
        for value, batches in cases.items():
            with self.subTest(value=value):
                jobs = running_jobs(workflows()["composer.yml"],
                                    Event("workflow_dispatch", CANDIDATE, inputs={"mutation": value}))
                self.assertEqual(json.loads(jobs["batches"]["outputs"]["batches"]), batches)
                self.assertEqual(set(jobs["mutation"]["checks"]), mutation_checks(batches))
                self.assertEqual(len(jobs["mutation"]["checks"]), 3 * len(batches))

    def test_runs_no_mutation_job_for_an_input_with_spaces_only(self):
        for successes in ((), ("Composer",)):
            with self.subTest(successes=successes):
                event = Event("workflow_dispatch", CANDIDATE, inputs={"mutation": "  "},
                              successful_workflows=successes)
                jobs = running_jobs(workflows()["composer.yml"], event)
                self.assertEqual(jobs["batches"]["outputs"]["batches"], "[]")
                self.assertEqual(set(jobs), {"batches", "check"})
                self.assertEqual(set(jobs["check"]["checks"]), COMPOSER)

    def test_refuses_an_unknown_batch_name_before_the_mutation_jobs(self):
        result, output = plan_step({"MUTATION_BATCHES": "oauth-schema no-such-batch"})
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("No mutation batch has the name no-such-batch.", result.stderr)
        self.assertEqual(output, "")

    def test_runs_no_harness_job_after_a_manual_run_with_an_unknown_batch(self):
        for ref in (CANDIDATE, MAIN):
            with self.subTest(ref=ref):
                event = Event("workflow_dispatch", ref, inputs={"mutation": "no-such-batch"})
                jobs = running_jobs(workflows()["composer.yml"], event)
                self.assertEqual(list(jobs), ["batches"])

    def test_refuses_a_domain_file_without_batch_before_the_mutation_jobs(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            for path in ("scripts/ci-mutation.sh", "scripts/mutation-batches.php"):
                (root / path).parent.mkdir(parents=True, exist_ok=True)
                shutil.copy(ROOT / path, root / path)
            (root / "src/OAuth").mkdir(parents=True)
            for name in ("A.php", "B.php"):
                (root / "src/OAuth" / name).write_text("<?php", encoding="utf-8")
            (root / "tests/Mutation").mkdir(parents=True)
            (root / "tests/Mutation/batches.json").write_text(json.dumps({
                "domains": {"oauth": ["src/OAuth/"]},
                "batches": [{"name": "one", "domain": "oauth", "mode": 0, "min": 50.0, "files": ["src/OAuth/A.php"]}],
            }), encoding="utf-8")
            (root / "vendor").symlink_to(ROOT / "vendor")
            result, output = plan_step({"MUTATION_BATCHES": "all"}, root)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(result.stderr, "src/OAuth/B.php is in no mutation batch.\n")
        self.assertEqual(output, "")

    def test_keeps_the_jobs_of_a_run_under_the_account_limit(self):
        # After the manifest check, the nightly harness and mutation jobs can overlap the host jobs.
        event = Event("schedule", cron=NIGHTLY)
        composer = running_jobs(workflows()["composer.yml"], event)
        others = len(composer["check"]["checks"]) + len(running_jobs(workflows()["bookstack.yml"], event)["host"]["checks"])
        limit = composer["mutation"]["max-parallel"]
        self.assertGreater(limit, 0)
        self.assertLessEqual(others + max(limit, len(composer["batches"]["checks"])), ACCOUNT_JOBS)
        self.assertLess(limit, len(composer["mutation"]["checks"]))


class ComposerCoverage(TestCase):
    def test_has_no_coverage_override(self):
        for event in (*NO_BATCH_EVENTS, Event("schedule", cron=NIGHTLY)):
            with self.subTest(event=event):
                self.assertNotIn("COVERAGE_REFERENCE", composer_job(event)["envs"][0])
        self.assertNotIn("coverage", workflows()["composer.yml"]["on"]["workflow_dispatch"]["inputs"])


# Coverage durations in seconds. See scripts/check-coverage.sh for the unit source, and CONTRIBUTING.md,
# section Time limits of both HTTP modes, for the HTTP source.
UNIT_COVERAGE_SECONDS = 10.54
HTTP_MODES_SECONDS = 686.4


class TimeLimits(TestCase):
    """Each time limit is at least 1.5 times the reference duration."""

    def test_rounds_each_mutation_batch_limit_up_to_a_whole_minute(self):
        script = (ROOT / "scripts/check-mutation.sh").read_text(encoding="utf-8")
        # Run the limit calculations in Bash without starting BookStack or Pest.
        [default] = re.findall(r"^limit=.*$", script, re.MULTILINE)
        start = script.index("    local batch_processes=")
        end = script.index("    printf ", start)
        calculate = f"""
            processes=$1
            {default}
            batch_limit_for() {{
                local name=$1 cpu_list=0,1,2,3
                {script[start:end]}
                echo "$batch_limit"
            }}
            batch_limit_for "$2"
        """
        for cpus, name in itertools.product((1, 2, 4), BATCHES):
            with self.subTest(cpus=cpus, batch=name):
                seconds = SINGLE_CPU_SECONDS if cpus == 1 else BATCH_SECONDS.get(name, DEFAULT_BATCH_SECONDS)
                limit = subprocess.check_output(["bash", "-eu", "-c", calculate, "bash", str(cpus), name])
                self.assertEqual(int(limit), math.ceil(1.5 * seconds / 60) * 60)

    def test_gives_the_coverage_suites_time_to_finish(self):
        script = (ROOT / "scripts/check-coverage.sh").read_text(encoding="utf-8")
        unit = re.findall(r'^TMPDIR=\S+ timeout --kill-after=\d+s (\d+)s "\$pest_php" ', script, re.MULTILINE)
        self.assertEqual(len(unit), 1)
        self.assertGreaterEqual(int(unit[0]), 1.5 * UNIT_COVERAGE_SECONDS)

        http = re.findall(r"^time timeout --kill-after=\d+s (\d+)s scripts/run-parallel\.sh ", script, re.MULTILINE)
        self.assertEqual(len(http), 1)
        self.assertGreaterEqual(int(http[0]), 1.5 * HTTP_MODES_SECONDS)
        self.assertLessEqual(int(http[0]), 2 * HTTP_MODES_SECONDS)

    def test_gives_the_composer_job_a_limit(self):
        for event in (*NO_BATCH_EVENTS, Event("schedule", cron=NIGHTLY)):
            with self.subTest(event=event):
                for timeout in composer_job(event)["timeouts"]:
                    self.assertGreaterEqual(timeout, 1.5 * COMPOSER_MINUTES)
                    self.assertLessEqual(timeout, 2 * COMPOSER_MINUTES)

    def test_gives_the_manifest_check_and_the_mutation_jobs_a_limit(self):
        jobs = running_jobs(workflows()["composer.yml"], Event("schedule", cron=NIGHTLY))
        [timeout] = jobs["batches"]["timeouts"]
        self.assertGreaterEqual(timeout, 1.5 * PLAN_MINUTES)
        self.assertLessEqual(timeout, 5)
        for timeout in jobs["mutation"]["timeouts"]:
            self.assertGreaterEqual(timeout, 1.5 * MUTATION_MINUTES)
            self.assertLess(timeout, 2 * MUTATION_MINUTES)

    def test_gives_the_host_job_a_limit(self):
        for event in (*NO_BATCH_EVENTS, Event("schedule", cron=NIGHTLY)):
            host = running_jobs(workflows()["bookstack.yml"], event)["host"]
            for matrix, timeout in zip(host["matrices"], host["timeouts"], strict=True):
                with self.subTest(event=event, matrix=matrix):
                    minutes = HOST_SECONDS[matrix["php"], matrix["resolution"]] / 60
                    self.assertGreaterEqual(timeout, 1.5 * minutes)
                    self.assertLess(timeout, 2 * minutes)


class Model(TestCase):
    def test_rejects_the_filters_and_expressions_that_it_does_not_know(self):
        unknown = [
            ({"on": {"push": {"branches-ignore": ["main"]}}, "jobs": {}}, Event("push")),
            ({"on": {"push": {"tags": ["v*"]}}, "jobs": {}}, Event("push")),
            ({"on": {"pull_request": {"branches": ["main"]}}, "jobs": {}}, Event("pull_request")),
            ({"on": {"push": {"branches": ["DEV-?"]}}, "jobs": {}}, Event("push")),
            ({"on": {"push": ""}, "jobs": {"job": {"if": "contains(github.ref, 'DEV')"}}}, Event("push")),
            ({"on": {"push": ""}, "jobs": {"job": {"if": "github.head_ref == 'main'"}}}, Event("push")),
            ({"on": {"push": ""}, "jobs": {"job": {"if": "!github.ref == 'main'"}}}, Event("push")),
        ]
        for workflow, event in unknown:
            with self.subTest(workflow=workflow), self.assertRaises(AssertionError):
                running_jobs(workflow, event)

    def test_gives_the_value_of_the_first_true_case(self):
        context = {"github.event_name": "push", "inputs.mutation": None}
        self.assertEqual(evaluate("${{ case(github.event_name == 'schedule', 100, 15) }}", context, []), 15)
        self.assertEqual(evaluate("case(github.event_name != 'push', 'a', github.event_name == 'push', 'b', 'c')",
                                  context, []), "b")
        self.assertEqual(evaluate("case(github.event_name != 'push', 'a', 'c')", context, []), "c")
        with self.assertRaises(AssertionError):
            evaluate("case(github.event_name == 'push', 'a')", context, [])
        with self.assertRaises(AssertionError):
            evaluate("case(inputs.mutation, 'a', 'b')", context, [])

    def test_gives_the_json_value_of_from_json(self):
        context = {"needs.plan.outputs.list": '["a", "b"]'}
        self.assertEqual(evaluate("${{ fromJSON(needs.plan.outputs.list) }}", context, []), ["a", "b"])

    def test_adds_the_success_of_the_needed_jobs_to_a_condition_without_status_function(self):
        workflow = {"on": {"push": ""}, "jobs": {
            "first": {"if": "github.event_name == 'schedule'"},
            "second": {"needs": "first", "if": "github.event_name == 'push'"},
            "third": {"needs": "first", "if": "${{ always() && github.event_name == 'push' }}"},
        }}
        self.assertEqual(list(running_jobs(workflow, Event("push"))), ["third"])

    def test_compares_strings_without_case(self):
        for ref in ("refs/heads/main", "refs/heads/Main", "refs/heads/MAIN"):
            with self.subTest(ref=ref):
                self.assertTrue(evaluate("github.ref == 'refs/heads/main'", {"github.ref": ref}, []))
                self.assertFalse(evaluate("github.ref != 'refs/heads/main'", {"github.ref": ref}, []))
        self.assertFalse(evaluate("github.ref == 'refs/heads/main'", {"github.ref": CANDIDATE}, []))

    def test_runs_a_schedule_only_for_its_cron(self):
        for schedule in ([], "", [{"cron": NIGHTLY}]):
            workflow = {"on": {"schedule": schedule}, "jobs": {"job": {}}}
            with self.subTest(schedule=schedule):
                self.assertEqual(running_jobs(workflow, Event("schedule", cron=WEEKLY)), {})
        workflow = {"on": {"schedule": [{"cron": NIGHTLY}, {"cron": WEEKLY}]}, "jobs": {"job": {}}}
        self.assertEqual(list(running_jobs(workflow, Event("schedule", cron=WEEKLY))), ["job"])

    def test_follows_the_branch_and_path_patterns(self):
        self.assertTrue(matches(["DEV-*"], "DEV-12-change"))
        self.assertFalse(matches(["DEV-*"], "DEV-12/change"))
        self.assertTrue(matches([".github/workflows/**"], ".github/workflows/zizmor.yml"))
        self.assertFalse(matches([".github/workflows/**"], ".github/dependabot.yml"))


if __name__ == "__main__":
    main()
