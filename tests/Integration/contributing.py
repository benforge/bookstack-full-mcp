"""Check the contribution guide, the bug report form and their links."""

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
INTERNAL_DATA = re.compile(r"paperclip|dev factory|codefactory|dropbox|/home/", re.I)


def text(path):
    return path.read_text(encoding="utf-8")


def sections(markdown):
    parts = re.split(r"^## (.+)$", markdown, flags=re.M)
    return dict(zip(parts[1::2], parts[2::2]))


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


class PublicDocuments(TestCase):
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
