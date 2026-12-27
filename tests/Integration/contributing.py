"""Check the contribution guide, the bug report form and their links."""

import json
import re
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
CONTRIBUTING = ROOT / "CONTRIBUTING.md"
TEMPLATES = ROOT / ".github/ISSUE_TEMPLATE"
BUG_FORM = TEMPLATES / "bug_report.yml"
REPOSITORY = "https://github.com/benforge/bookstack-full-mcp"
PRIVATE_CHANNEL = f"{REPOSITORY}/security/advisories"
REPORT_VERSIONS = {
    "bookstack-version": "BookStack",
    "php-version": "PHP",
    "module-version": "module",
    "mcp-client": "MCP client",
}
FORM_TYPES = {"markdown", "input", "textarea", "dropdown", "checkboxes"}
PREREQUISITES = {
    "PHP": "https://www.php.net/manual/en/install.php",
    "Composer": "https://getcomposer.org/download/",
    "Python": "https://www.python.org/downloads/",
    "PyYAML": "https://pyyaml.org/wiki/PyYAMLDocumentation",
    "zizmor": "https://docs.zizmor.sh/installation/",
    "curl": "https://curl.se/download.html",
}
PYTHON_MINIMUM = "Python 3.10 or later"
CONFORMANCE_RUNNER = "`tests/Integration/conformance-runner.py`"
INTEGRATION = ROOT / "tests/Integration"
CHECK_GROUPS = ("Standalone checks", "Checks with a host or a test environment")
FORK_DOCUMENTS = (
    "https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows"
    "#workflows-in-forked-repositories",
    "https://docs.github.com/en/actions/how-tos/manage-workflow-runs/approve-runs-from-forks",
    "https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features"
    "/enabling-features-for-your-repository/managing-github-actions-settings-for-a-repository"
    "#controlling-changes-from-forks-to-workflows-in-public-repositories",
)
FORK_SETTING = "**Require approval for all external contributors**"
INTERNAL_DATA = re.compile(r"paperclip|dev factory|codefactory|dropbox|/home/", re.I)
AFFILIATION = (
    "BookStack Full MCP is an independent, unofficial project. It is not affiliated with the "
    "[BookStack project](https://codeberg.org/bookstack/bookstack). "
)
README_NOTICE = AFFILIATION + (
    "For help with this module, [report a problem](docs/guide/index.md#report-a-problem) "
    "to this project, not to the BookStack project."
)
GUIDE_NOTICE = AFFILIATION + "For help with this module, see [Report a problem](#report-a-problem)."
# A mention of the BookStack project that is not the text of its link: the instruction not to report to it.
NOT_TO_BOOKSTACK = re.compile(r"(?<!\[)BookStack project(?!\])")


def text(path):
    return path.read_text(encoding="utf-8")


def sections(markdown):
    parts = re.split(r"^## (.+)$", markdown, flags=re.M)
    return dict(zip(parts[1::2], parts[2::2]))


def subsections(markdown):
    parts = re.split(r"^### (.+)$", markdown, flags=re.M)
    return {heading: re.split(r"^## ", body, flags=re.M)[0] for heading, body in zip(parts[1::2], parts[2::2])}


def harness_php_version():
    workflow = yaml.load(text(ROOT / ".github/workflows/composer.yml"), Loader=yaml.BaseLoader)
    steps = workflow["jobs"]["check"]["steps"]
    return next(step["with"]["php-version"] for step in steps if "php-version" in step.get("with", {}))


def slugs(markdown):
    return [re.sub(r"[^\w -]", "", heading.lower()).replace(" ", "-")
            for heading in re.findall(r"^#+ (.+)$", markdown, re.M)]


class ContributionGuide(TestCase):
    def setUp(self):
        self.assertTrue(CONTRIBUTING.is_file(), "Missing CONTRIBUTING.md")
        self.guide = text(CONTRIBUTING)
        self.sections = sections(self.guide)

    def test_gives_the_harness_and_the_red_then_green_cycle(self):
        self.assertIn("composer install\ncomposer check\n", self.guide)
        change = self.sections["Make a change"]
        red = change.index("fails for the expected reason")
        green = change.index("makes the test pass")
        self.assertLess(red, green, "Expected the failing test before the change")
        self.assertIn("`composer check`", change)

    def test_explains_the_rules_for_ai_contributions(self):
        self.assertIn(
            "You can use AI tools for a contribution. You must understand and test your change. The same review applies.",
            self.sections["Make a change"].strip().split("\n\n")[1],
        )

    def test_lists_the_local_prerequisites(self):
        setup = self.sections["Set up"]
        for name, url in PREREQUISITES.items():
            with self.subTest(prerequisite=name):
                self.assertIn(f"[{name}]({url})", setup)
        self.assertIn(f"PHP {harness_php_version()}", setup)
        self.assertIn("`composer check-platform-reqs --lock`", setup)
        self.assertIn("`.github/workflows/zizmor.yml`", setup)
        self.assertIn(PYTHON_MINIMUM, setup)

    def test_gives_the_system_that_the_conformance_runner_needs(self):
        setup = self.sections["Set up"]
        line = next((line for line in setup.splitlines() if CONFORMANCE_RUNNER in line), "")
        for detail in (f"[curl]({PREREQUISITES['curl']})", "Linux", "`/proc`"):
            with self.subTest(detail=detail):
                self.assertIn(detail, line)

    def test_separates_standalone_checks_from_checks_with_an_environment(self):
        groups = subsections(self.guide)
        listed = {}
        for group in CHECK_GROUPS:
            with self.subTest(group=group):
                self.assertIn(group, groups)
                listed[group] = set(re.findall(r"tests/Integration/([\w.-]+)", groups.get(group, "")))
        standalone, environment = (listed.get(group, set()) for group in CHECK_GROUPS)
        self.assertEqual(standalone & environment, set())
        self.assertEqual(standalone | environment, {path.name for path in INTEGRATION.iterdir() if path.is_file()})

    def test_composer_check_runs_the_documented_standalone_files(self):
        section = subsections(self.guide)["Standalone checks"]
        paths = re.findall(r"^- `(tests/Integration/[\w.-]+)`$", section, re.M)
        expected = {f"{'python3' if path.endswith('.py') else 'bash'} {path}" for path in paths}
        scripts = json.loads(text(ROOT / "composer.json"))["scripts"]
        launched = set(scripts.get("check-standalone", [])) if "@check-standalone" in scripts["check-steps"] else set()
        self.assertSetEqual(expected, launched)

    def test_separates_fork_ci_from_review(self):
        self.assertIn("Pull requests from forks", self.sections)
        forks = self.sections["Pull requests from forks"]
        for detail in ("`pull_request`", "read-only", "secrets", "approve", "review"):
            with self.subTest(detail=detail):
                self.assertIn(detail, forks)
        for url in FORK_DOCUMENTS:
            with self.subTest(url=url):
                self.assertIn(f"]({url})", forks)
        self.assertNotIn("before CI runs it", self.guide)

    def test_gives_the_effect_of_the_approval_setting_as_a_condition(self):
        forks = self.sections["Pull requests from forks"]
        rule = next((paragraph for paragraph in forks.split("\n\n") if FORK_SETTING in paragraph), "")
        for detail in (f"If the {FORK_SETTING} setting is on", "external contributor", "write access",
                       "contributed before"):
            with self.subTest(detail=detail):
                self.assertIn(detail, rule)
        self.assertNotRegex(forks, r"(?i)this repository (uses|requires|has)")

    def test_asks_for_the_four_versions_and_the_private_channel(self):
        bug = self.sections["Report a bug"]
        self.assertIn(f"]({REPOSITORY}/issues/new?template={BUG_FORM.name})", bug)
        self.assertTrue(BUG_FORM.is_file(), "Missing .github/ISSUE_TEMPLATE/bug_report.yml")
        for name in REPORT_VERSIONS.values():
            with self.subTest(version=name):
                self.assertIn(f"{name} version", bug)
        self.assertIn("](SECURITY.md)", self.sections["Report a vulnerability"])

    def test_keeps_review_and_integration_with_the_maintainers(self):
        review = self.sections["Review and integration"]
        for detail in ("full SHA", "CI", "`main`"):
            with self.subTest(detail=detail):
                self.assertIn(detail, review)

    def test_links_to_the_project_documents(self):
        for target in ("README.md", "docs/guide/index.md", "CHANGELOG.md", "SECURITY.md"):
            with self.subTest(target=target):
                self.assertIn(f"]({target})", self.guide)
        self.assertIn("](CONTRIBUTING.md)", text(ROOT / "README.md"))


class BugForm(TestCase):
    def setUp(self):
        self.assertTrue(BUG_FORM.is_file(), "Missing .github/ISSUE_TEMPLATE/bug_report.yml")
        self.form = yaml.safe_load(text(BUG_FORM))

    def test_has_a_valid_issue_form_shape(self):
        for key in ("name", "description"):
            self.assertIsInstance(self.form[key], str)
            self.assertTrue(self.form[key].strip())
        ids = []
        for element in self.form["body"]:
            with self.subTest(element=element.get("id", element["type"])):
                self.assertIn(element["type"], FORM_TYPES)
                self.assertIsInstance(element["attributes"], dict)
                if element["type"] == "markdown":
                    self.assertTrue(element["attributes"]["value"].strip())
                else:
                    self.assertRegex(element["id"], r"^[a-z][a-z0-9-]*$")
                    self.assertTrue(element["attributes"]["label"].strip())
                    ids.append(element["id"])
        self.assertEqual(len(ids), len(set(ids)), "Expected unique element IDs")

    def test_requires_the_four_versions(self):
        elements = {element.get("id"): element for element in self.form["body"]}
        for element_id, name in REPORT_VERSIONS.items():
            with self.subTest(version=element_id):
                element = elements[element_id]
                self.assertEqual(element["type"], "input")
                self.assertIn(name, element["attributes"]["label"])
                self.assertIs(element["validations"]["required"], True)

    def test_sends_vulnerabilities_to_the_private_channel(self):
        notes = "\n".join(element["attributes"]["value"] for element in self.form["body"]
                          if element["type"] == "markdown")
        for target in ("SECURITY.md", "CONTRIBUTING.md"):
            with self.subTest(target=target):
                self.assertIn(f"]({REPOSITORY}/blob/main/{target})", notes)
        configuration = yaml.safe_load(text(TEMPLATES / "config.yml"))
        self.assertIn(PRIVATE_CHANNEL, [link["url"] for link in configuration["contact_links"]])
        self.assertIn(f"]({PRIVATE_CHANNEL})", text(ROOT / "SECURITY.md"))

    def test_security_policy_describes_the_active_channel(self):
        reports = sections(text(ROOT / "SECURITY.md"))["Private reports"]
        self.assertIn(f"]({PRIVATE_CHANNEL})", reports)
        self.assertIn("**Report a vulnerability**", reports)
        self.assertNotRegex(reports, r"(?i)pending|activation|when GitHub shows")


class PublicDocuments(TestCase):
    def test_readme_states_that_the_project_is_independent_before_quick_start(self):
        introduction = text(ROOT / "README.md").split("\n## Quick start\n", 1)[0]
        self.assertEqual(introduction.strip().split("\n\n")[2:], [README_NOTICE])

    def test_readme_explains_how_the_project_is_made_before_the_license(self):
        readme = sections(text(ROOT / "README.md"))
        self.assertEqual(list(readme)[-2:], ["How this project is made", "License"])
        self.assertEqual(
            readme["How this project is made"].strip(),
            "AI coding agents write the code, the tests, and the documentation of this project. "
            "They use Claude and Codex models. An agent that uses the other model reviews each change. "
            "Each change must pass the full test harness and the CI before it goes into `main`. "
            "The maintainer decides the scope and approves each release.",
        )

    def test_readme_ends_the_license_section_with_the_trade_mark_notice(self):
        license_section = sections(text(ROOT / "README.md"))["License"]
        self.assertEqual(license_section.strip().splitlines()[-1], "BookStack® is a registered trade mark of Daniel Brown.")

    def test_guide_states_that_the_project_is_independent_before_the_page_list(self):
        introduction = text(ROOT / "docs/guide/index.md").split("\n1. ", 1)[0]
        self.assertEqual(introduction.strip().split("\n\n")[2:], [GUIDE_NOTICE])

    def test_guide_reports_module_problems_to_this_project(self):
        guide = sections(text(ROOT / "docs/guide/index.md"))
        self.assertIn("Do not report problems with this module to the BookStack project.", guide["Report a problem"])

    def test_readme_and_guide_give_each_notice_once_and_one_report_procedure(self):
        guide = text(ROOT / "docs/guide/index.md")
        for name in ("README.md", "docs/guide/index.md"):
            page = text(ROOT / name)
            with self.subTest(file=name):
                self.assertEqual(len(re.findall(r"(?i)\bindependent\b", page)), 1)
                self.assertEqual(len(NOT_TO_BOOKSTACK.findall(page)), 1)
        self.assertNotRegex(text(ROOT / "README.md"), r"(?i)open an issue|/issues\b")
        self.assertEqual(len(re.findall(r"(?i)open an issue", guide)), 1)
        self.assertIn("Open an issue", sections(guide)["Report a problem"])

    def files(self):
        names = ("README.md", "CONTRIBUTING.md", "CHANGELOG.md", "SECURITY.md")
        paths = [ROOT / name for name in names]
        paths += sorted((ROOT / "docs/guide").glob("*.md")) + sorted(TEMPLATES.glob("*.yml"))
        return [path for path in paths if path.is_file()]

    def test_links_resolve(self):
        for path in self.files():
            for target in re.findall(r"\]\(([^\s)]+)\)", text(path)):
                if target.startswith(f"{REPOSITORY}/blob/main/"):
                    target = str(ROOT / target.removeprefix(f"{REPOSITORY}/blob/main/"))
                elif "://" in target:
                    continue
                name, _, fragment = target.partition("#")
                with self.subTest(file=path.name, target=target):
                    destination = path.parent / name if name else path
                    self.assertTrue(destination.is_file())
                    if fragment:
                        self.assertIn(fragment, slugs(text(destination)))

    def test_contain_no_internal_data(self):
        paths = self.files() + sorted((ROOT / ".github").rglob("*.yml"))
        for path in paths:
            with self.subTest(file=str(path.relative_to(ROOT))):
                self.assertIsNone(INTERNAL_DATA.search(text(path)))


if __name__ == "__main__":
    main()
