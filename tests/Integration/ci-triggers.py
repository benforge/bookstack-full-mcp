"""Check which jobs of the workflows run for each GitHub event.

The model reads the `on` filters and the job `if` conditions of each workflow.
It knows only the filters and the expression forms that the workflows use now.
It fails on any other form, so that a new form gets its test first.
"""

import itertools
import os
import re
import subprocess
import tempfile
from dataclasses import dataclass, field
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOWS = ROOT / ".github/workflows"
MAIN = "refs/heads/main"
CANDIDATE = "refs/heads/DEV-1-sample-change"
# The documentation gives the branch filter of the candidates and its limit.
CANDIDATE_PATTERN = "matches the pattern `DEV-*`. The `*` does not match `/`"
SOURCE_CHANGE = ("src/Mcp/Server.php",)
WORKFLOW_CHANGE = (".github/workflows/composer.yml",)
DEPENDABOT_CHANGE = (".github/dependabot.yml",)
DOCUMENTATION_CHANGE = ("README.md",)
# The changes outside the paths that the audit watches.
UNWATCHED_CHANGES = (SOURCE_CHANGE, DOCUMENTATION_CHANGE)
NIGHTLY = "23 2 * * *"
WEEKLY = "41 3 * * 1"

COMPOSER = {f"Composer harness (PHP 8.5, {resolution})" for resolution in ("locked", "lowest", "latest")}
HOST = {f"BookStack host (PHP {php}, {resolution})" for php in ("8.3", "8.4", "8.5") for resolution in ("locked", "latest")}
CONFORMANCE = {f"MCP conformance ({profile})" for profile in ("2025-06-18", "2025-11-25", "2026-07-28")}
# The 12 required status checks of main, with their exact names.
REQUIRED = COMPOSER | HOST | CONFORMANCE
# This check runs only when a change touches a watched path. It is not a required status check.
ZIZMOR = {"Security audit of the workflows and the Dependabot configuration"}
WATCHED_PATHS = [".github/workflows/**", ".github/dependabot.yml"]
LATEST = {"Select the latest official suite release"}
# The workflows of the required status checks, with their schedules.
SCHEDULES = {"bookstack.yml": [NIGHTLY], "composer.yml": [NIGHTLY], "conformance.yml": [WEEKLY]}

FILTERS = {"push": {"branches", "paths"}, "pull_request": {"paths"}, "workflow_dispatch": {"inputs"}}
FUNCTIONS = {"always()": True, "cancelled()": False, "failure()": False}
TOKEN = re.compile(r"\s*(?:(?P<string>'[^']*')|(?P<number>\d+)|(?P<operator>==|!=|&&|\|\||!|\(|\)|,)"
                   r"|(?P<call>case\()|(?P<function>[a-z]+\(\))|(?P<name>[A-Za-z_][\w-]*(?:\.[A-Za-z_][\w-]*)+))")
OPERATORS = {"==": "==", "!=": "!=", "&&": "and", "||": "or", "!": "not", "(": "(", ")": ")", ",": ","}
STEP_OUTPUT = re.compile(r"\bsteps\.([\w-]+)\.outputs\.(\w+)\b")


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
    # The Python text holds only the literals, the Text strings, case() and the operators of the token table.
    return eval(" ".join(python), {"__builtins__": {}, "Text": Text, "case": case})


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


def check_names(key, job):
    strategy = job.get("strategy", {})
    matrix = strategy.get("matrix", {})
    if set(matrix) & {"include", "exclude"}:
        raise AssertionError("The model does not know matrix include and exclude.")
    names = []
    for values in itertools.product(*matrix.values()):
        name = job.get("name", key)
        for variable, value in zip(matrix, values):
            name = name.replace(f"${{{{ matrix.{variable} }}}}", value)
        names.append(name)
    return names


def running_jobs(workflow, event):
    """Returns the jobs that run, with their environment and time limit, for the event."""
    if not triggered(workflow, event):
        return {}
    context, ran, jobs = context_of(event, workflow), {}, {}
    for key, job in workflow["jobs"].items():
        needs = job.get("needs", [])
        needs = [needs] if isinstance(needs, str) else needs
        ran[key] = evaluate(job.get("if", "success()"), context, [ran[need] for need in needs])
        if ran[key]:
            env = {name: evaluate(value, context, []) if "${{" in value else value
                   for name, value in job.get("env", {}).items()}
            timeout = job.get("timeout-minutes", "360")
            timeout = evaluate(timeout, context, []) if "${{" in timeout else int(timeout)
            jobs[key] = {"checks": check_names(key, job), "env": env, "timeout": timeout}
    return jobs


def workflows():
    return {path.name: load(path) for path in sorted(WORKFLOWS.glob("*.yml"))}


def checks(event):
    return {name for workflow in workflows().values()
            for job in running_jobs(workflow, event).values() for name in job["checks"]}


class CandidateBranchPush(TestCase):
    def test_runs_the_required_checks_without_the_audit_for_an_unwatched_change(self):
        for files in UNWATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", CANDIDATE, files)), REQUIRED)

    def test_runs_the_required_checks_and_the_audit_for_a_watched_change(self):
        for files in (WORKFLOW_CHANGE, DEPENDABOT_CHANGE):
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", CANDIDATE, files)), REQUIRED | ZIZMOR)

    def test_runs_the_pinned_conformance_suite(self):
        jobs = running_jobs(workflows()["conformance.yml"], Event("push", CANDIDATE, SOURCE_CHANGE))
        self.assertEqual(list(jobs), ["conformance"])
        self.assertEqual(jobs["conformance"]["env"]["SUITE_TRACK"], "pinned")

    def test_does_not_run_for_tags_and_other_branches(self):
        for ref in ("refs/tags/v0.2.0", "refs/heads/dependabot/composer/composer-1", "refs/heads/feature",
                    "refs/heads/DEV-1/nested", "refs/heads/release-DEV-1"):
            with self.subTest(ref=ref):
                self.assertEqual(checks(Event("push", ref, SOURCE_CHANGE)), set())


class MainPush(TestCase):
    def test_runs_the_required_checks_without_the_audit_for_an_unwatched_change(self):
        for files in UNWATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", MAIN, files)), REQUIRED)

    def test_runs_the_required_checks_and_the_audit_for_a_watched_change(self):
        for files in (WORKFLOW_CHANGE, DEPENDABOT_CHANGE):
            with self.subTest(files=files):
                self.assertEqual(checks(Event("push", MAIN, files)), REQUIRED | ZIZMOR)


class PullRequest(TestCase):
    def test_audits_the_workflows_only_when_they_change(self):
        for files in UNWATCHED_CHANGES:
            with self.subTest(files=files):
                self.assertEqual(checks(Event("pull_request", "refs/pull/1/merge", files)), REQUIRED)
        for files in (WORKFLOW_CHANGE, DEPENDABOT_CHANGE):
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
        self.assertEqual({name: crons for name, crons in schedules.items() if crons}, SCHEDULES)


class Audit(TestCase):
    def test_push_and_pull_request_watch_the_same_paths(self):
        events = workflows()["zizmor.yml"]["on"]
        self.assertEqual(events["pull_request"], {"paths": WATCHED_PATHS})
        self.assertEqual(events["push"], {"branches": ["main", "DEV-*"], "paths": WATCHED_PATHS})


class Schedule(TestCase):
    def test_runs_the_composer_and_host_matrices_each_night(self):
        self.assertEqual(checks(Event("schedule", cron=NIGHTLY)), COMPOSER | HOST)

    def test_runs_the_latest_suite_each_week(self):
        jobs = running_jobs(workflows()["conformance.yml"], Event("schedule", cron=WEEKLY))
        self.assertEqual(list(jobs), ["latest", "conformance"])
        self.assertEqual(jobs["conformance"]["env"]["SUITE_TRACK"], "latest")
        self.assertEqual(checks(Event("schedule", cron=WEEKLY)), CONFORMANCE | LATEST)


class ManualRun(TestCase):
    def test_runs_the_pinned_suite_on_any_branch(self):
        for ref in (MAIN, CANDIDATE):
            with self.subTest(ref=ref):
                self.assertEqual(checks(Event("workflow_dispatch", ref)), REQUIRED)

    def test_selects_the_latest_suite_on_main_only(self):
        conformance = workflows()["conformance.yml"]
        latest = Event("workflow_dispatch", MAIN, inputs={"suite": "latest"})
        jobs = running_jobs(conformance, latest)
        self.assertEqual(list(jobs), ["latest", "conformance"])
        self.assertEqual(jobs["conformance"]["env"]["SUITE_TRACK"], "latest")
        self.assertEqual(running_jobs(conformance, Event("workflow_dispatch", CANDIDATE, inputs={"suite": "latest"})), {})


def step_outputs(job, condition, event):
    """Runs the steps whose outputs the condition reads, as the runner does, and gives these outputs.

    The runner runs a step without shell as bash -e {0}, section defaults.run.shell of
    https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax
    """
    outputs = {}
    for step_id, name in STEP_OUTPUT.findall(condition):
        # A step output that the step did not set is null.
        outputs[f"steps.{step_id}.outputs.{name}"] = None
    for step_id in {step_id for step_id, _ in STEP_OUTPUT.findall(condition)}:
        step = next(step for step in job["steps"] if step.get("id") == step_id)
        if set(step) != {"name", "id", "run"}:
            raise AssertionError(f"The model does not know this step: {step}")
        with tempfile.TemporaryDirectory() as folder:
            script, output = Path(folder) / "step.sh", Path(folder) / "output"
            script.write_text(step["run"], encoding="utf-8")
            output.touch()
            environment = {"PATH": os.environ["PATH"], "GITHUB_REF": event.ref,
                           "GITHUB_EVENT_NAME": event.name, "GITHUB_OUTPUT": str(output)}
            subprocess.run(["bash", "-e", str(script)], env=environment, check=True)
            for line in output.read_text(encoding="utf-8").splitlines():
                name, value = line.split("=", 1)
                outputs[f"steps.{step_id}.outputs.{name}"] = value
    return outputs


def save_runs(workflow, job, event):
    """Tells whether the save step of the Composer cache runs, after the success of the steps before it."""
    step = next(step for step in job["steps"] if step.get("uses", "").startswith("actions/cache/save@"))
    condition = step.get("if", "success()")
    context = {**context_of(event, workflow), **step_outputs(job, condition, event)}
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
        self.assertEqual(len(REQUIRED), 12)
        names = [name for workflow in workflows().values() for key, job in workflow["jobs"].items()
                 for name in check_names(key, job)]
        self.assertEqual(sorted(set(names) - LATEST), sorted(REQUIRED | ZIZMOR))
        self.assertEqual(len(names), len(set(names)))


def batch_commands(env):
    """Runs scripts/ci-mutation.sh with the environment of a job and a stub Composer.

    Gives the arguments of each Composer call.
    """
    with tempfile.TemporaryDirectory() as folder:
        stub, log = Path(folder) / "composer", Path(folder) / "calls"
        stub.write_text('#!/usr/bin/env bash\nprintf \'%s\\n\' "$*" >> "$STUB_LOG"\n', encoding="utf-8")
        stub.chmod(0o755)
        environment = {"PATH": f"{folder}:{os.environ['PATH']}", "STUB_LOG": str(log),
                       "MUTATION_BATCHES": env["MUTATION_BATCHES"]}
        subprocess.run(["bash", str(ROOT / "scripts/ci-mutation.sh")], cwd=ROOT, env=environment, check=True,
                       capture_output=True, text=True)
        return log.read_text(encoding="utf-8").splitlines() if log.is_file() else []


def composer_job(event):
    return running_jobs(workflows()["composer.yml"], event)["check"]


# Measured durations of each kind of job, in minutes. The Composer job takes up to 8 minutes before
# the mutation batches, and the batches take up to 58 minutes more. The host job takes up to
# 12 minutes and 53 seconds with the two HTTP modes one after the other.
COMPOSER_MINUTES = 8
MUTATION_MINUTES = 8 + 58
HOST_MINUTES = 12 + 53 / 60
NO_BATCH_EVENTS = (Event("push", CANDIDATE, SOURCE_CHANGE), Event("push", MAIN, SOURCE_CHANGE),
                   Event("pull_request", "refs/pull/1/merge", SOURCE_CHANGE),
                   Event("workflow_dispatch", CANDIDATE), Event("workflow_dispatch", MAIN))


class ComposerMutation(TestCase):
    """The mutation batches run each night and on request only."""

    def test_runs_no_batch_for_a_push_a_pull_request_or_a_manual_run_without_batches(self):
        for event in NO_BATCH_EVENTS:
            with self.subTest(event=event):
                job = composer_job(event)
                self.assertEqual(job["env"]["MUTATION_BATCHES"], "")
                self.assertEqual(batch_commands(job["env"]), [])

    def test_runs_all_the_batches_each_night(self):
        job = composer_job(Event("schedule", cron=NIGHTLY))
        self.assertEqual(job["env"]["MUTATION_BATCHES"], "all")
        self.assertEqual(batch_commands(job["env"]), ["mutation -v"])

    def test_runs_the_batches_of_the_manual_input(self):
        cases = {"oauth-schema": ["mutation -v -- oauth-schema"], "all": ["mutation -v"],
                 "oauth-schema rights-routing": ["mutation -v -- oauth-schema rights-routing"]}
        for value, commands in cases.items():
            with self.subTest(value=value):
                job = composer_job(Event("workflow_dispatch", CANDIDATE, inputs={"mutation": value}))
                self.assertEqual(job["env"]["MUTATION_BATCHES"], value)
                self.assertEqual(batch_commands(job["env"]), commands)


class ComposerCoverage(TestCase):
    def test_measures_the_coverage_without_the_reference_by_default(self):
        for event in (*NO_BATCH_EVENTS, Event("schedule", cron=NIGHTLY)):
            with self.subTest(event=event):
                self.assertEqual(composer_job(event)["env"]["COVERAGE_REFERENCE"], "measure")

    def test_enforces_the_reference_on_request(self):
        inputs = workflows()["composer.yml"]["on"]["workflow_dispatch"]["inputs"]
        self.assertEqual(inputs["coverage"]["options"], ["measure", "enforce"])
        for ref in (MAIN, CANDIDATE):
            with self.subTest(ref=ref):
                job = composer_job(Event("workflow_dispatch", ref, inputs={"coverage": "enforce"}))
                self.assertEqual(job["env"]["COVERAGE_REFERENCE"], "enforce")


class TimeLimits(TestCase):
    """Each time limit is at least 1.5 times the measured duration of its kind of job."""

    def test_gives_the_composer_job_a_limit_for_its_batches(self):
        for event in NO_BATCH_EVENTS:
            with self.subTest(event=event):
                timeout = composer_job(event)["timeout"]
                self.assertGreaterEqual(timeout, 1.5 * COMPOSER_MINUTES)
                self.assertLessEqual(timeout, 2 * COMPOSER_MINUTES)
        for event in (Event("schedule", cron=NIGHTLY),
                      Event("workflow_dispatch", CANDIDATE, inputs={"mutation": "oauth-schema"})):
            with self.subTest(event=event):
                self.assertGreaterEqual(composer_job(event)["timeout"], 1.5 * MUTATION_MINUTES)

    def test_gives_the_host_job_a_limit(self):
        for event in (Event("push", CANDIDATE, SOURCE_CHANGE), Event("schedule", cron=NIGHTLY)):
            with self.subTest(event=event):
                timeout = running_jobs(workflows()["bookstack.yml"], event)["host"]["timeout"]
                self.assertGreaterEqual(timeout, 1.5 * HOST_MINUTES)
                self.assertLess(timeout, 1.5 * 30)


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


class Documentation(TestCase):
    def test_gives_the_exact_pattern_of_the_candidate_branches(self):
        for path in (ROOT / "CONTRIBUTING.md", ROOT / "docs/conformance.md"):
            text = path.read_text(encoding="utf-8")
            with self.subTest(path=path.name):
                self.assertIn(CANDIDATE_PATTERN, text)
                self.assertNotIn("starts with `DEV-`", text)


if __name__ == "__main__":
    main()
