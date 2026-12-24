"""Check the 0.1 documentation entry points and local links."""

import re
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
CLIENT_STATUSES = {
    "End-to-end verification pending for 0.1": (
        "Claude Code CLI", "Codex CLI", "Codex desktop in local mode",
    ),
    "Untested and deferred for 0.1": (
        "Claude Desktop", "Claude web", "Codex Cloud",
    ),
}


class ReleaseGuide(TestCase):
    def test_readme_links_to_release_information(self):
        readme = (ROOT / "README.md").read_text()
        for target in ("docs/guide/index.md", "CHANGELOG.md", "SECURITY.md"):
            with self.subTest(target=target):
                self.assertIn(f"]({target})", readme)
                self.assertTrue((ROOT / target).is_file())

    def test_guide_covers_the_installed_module(self):
        guide = ROOT / "docs/guide"
        self.assertTrue((guide / "index.md").is_file(), "Missing guide entry point")
        text = "\n".join(path.read_text() for path in guide.glob("*.md"))
        for detail in (
            "bookstack:install-module", "bookstack-full-mcp:install",
            "mcp:read", "mcp:write", "bookstack_pages_read", "structuredContent",
            "Claude Code CLI", "Claude Desktop", "Claude web", "Codex CLI",
            "Codex desktop", "Codex Cloud",
        ):
            with self.subTest(detail=detail):
                self.assertIn(detail, text)

    def test_release_client_statuses(self):
        for name in ("README.md", "docs/guide/index.md"):
            lines = (ROOT / name).read_text().splitlines()
            for status, clients in CLIENT_STATUSES.items():
                with self.subTest(file=name, status=status):
                    expected = f"- **{status}**: {', '.join(clients)}."
                    self.assertTrue(expected in lines, f"Missing status line: {expected}")

        connect = (ROOT / "docs/guide/connect.md").read_text()
        sections = re.split(r"^## (.+)\n\n", connect, flags=re.M)
        procedures = dict(zip(sections[1::2], sections[2::2]))
        cloud_heading = "Codex Cloud on the web with a private plugin"
        for status, clients in CLIENT_STATUSES.items():
            for client in clients:
                heading = cloud_heading if client == "Codex Cloud" else client
                with self.subTest(procedure=heading):
                    self.assertIn(heading, procedures)
                    self.assertTrue(
                        procedures[heading].startswith(f"**{status}.**"),
                        f"Expected status before the procedure: {status}",
                    )

    def test_documentation_local_links_resolve(self):
        files = [ROOT / name for name in ("README.md", "CHANGELOG.md", "SECURITY.md")]
        files += sorted((ROOT / "docs/guide").glob("*.md"))
        for path in files:
            if not path.is_file():
                continue
            for target in re.findall(r"\]\(([^\s)]+)\)", path.read_text()):
                if "://" in target:
                    continue
                name, _, fragment = target.partition("#")
                with self.subTest(file=path.name, target=target):
                    destination = path.parent / name if name else path
                    self.assertTrue(destination.is_file())
                    if fragment:
                        headings = re.findall(r"^#+ (.+)$", destination.read_text(), re.M)
                        slugs = [re.sub(r"[^\w -]", "", heading.lower()).replace(" ", "-")
                                 for heading in headings]
                        self.assertIn(fragment, slugs)


if __name__ == "__main__":
    main()
