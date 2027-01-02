"""Check the bug report form, the documents for users and the links of the public documents."""

import re
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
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


def slugs(markdown):
    return [re.sub(r"[^\w -]", "", heading.lower()).replace(" ", "-")
            for heading in re.findall(r"^#+ (.+)$", markdown, re.M)]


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
    def test_readme_links_each_quality_badge_below_the_title(self):
        readme = text(ROOT / "README.md")
        images = "https://raw.githubusercontent.com/benforge/bookstack-full-mcp/badges"
        checks = "CONTRIBUTING.md#checks"
        mutation = "CONTRIBUTING.md#mutation-tests-of-oauth-and-the-rights"
        expected = [
            ("Test coverage", "coverage", "CONTRIBUTING.md#http-checks-of-the-installed-module"),
            ("Security mutation score", "security", mutation),
            ("Mutation score", "mutation", mutation),
            ("BookStack API", "routes", "docs/routes.md"),
            ("Official MCP tests", "mcp", "docs/conformance.md"),
            ("PHPStan", "phpstan", checks),
            ("Code quality", "quality", checks),
            ("Code simplicity", "simplicity", checks),
            ("Architecture", "architecture", checks),
            ("Code style", "style", checks),
        ]
        badges = "\n".join(f"[![{label}]({images}/{key}.svg)]({link})" for label, key, link in expected)
        self.assertEqual(readme.split("\n\n", 2)[:2], ["# BookStack Full MCP", badges])
        self.assertEqual(len(re.findall(r"(?i)!\[|<img\b", readme)), len(expected))

    def test_readme_states_that_the_project_is_independent_before_quick_start(self):
        introduction = text(ROOT / "README.md").split("\n## Quick start\n", 1)[0]
        self.assertEqual(introduction.strip().split("\n\n")[3:], [README_NOTICE])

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

    def test_readme_links_to_the_contribution_guide(self):
        self.assertIn("](CONTRIBUTING.md)", text(ROOT / "README.md"))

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
