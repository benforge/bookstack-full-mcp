"""Check the weekly dependency watch without the network.

The tests call the pure logic directly. The registry calls go to a local HTTP server.
"""

import json
import runpy
import tempfile
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts/dependency-watch.py"
WATCH = runpy.run_path(str(SCRIPT))
PYTHON_TOOLS = ["zizmor", "PyYAML", "jsonschema", "attrs", "jsonschema-specifications", "referencing",
                "rpds-py", "typing-extensions"]


def write(root, files):
    for name, content in files.items():
        path = Path(root, name)
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding="utf-8")


PIN_FORMS = {
    ".gitignore": "/vendor/\n/site/node_modules/\n",
    "composer.json": '{\n    "require": {\n        "php": "^8.3",\n        "acme/exact": "1.4.0",\n'
                     '        "acme/range": "^2.0"\n    }\n}\n',
    ".github/workflows/check.yml": (
        "jobs:\n"
        "  check:\n"
        "    services:\n"
        "      mysql:\n"
        "        image: ${{ inputs.database && 'mysql:8.4.13' || '' }}\n"
        "    steps:\n"
        "      - uses: actions/setup-node@0123456789abcdef0123456789abcdef01234567 # v6.0.0\n"
        "        with:\n"
        "          node-version: '24.24.0'\n"
        "      - uses: shivammathur/setup-php@0123456789abcdef0123456789abcdef01234567 # 2.41.0\n"
        "        with:\n"
        "          php-version: '8.5'\n"
        "          tools: composer:2.11.4\n"
        "      - uses: docker://alpine:3.22\n"
        "      - uses: zizmorcore/zizmor-action@0123456789abcdef0123456789abcdef01234567 # v0.9.2\n"
        "        with:\n"
        "          version: 1.33.1\n"
        "      - run: |\n"
        "          python -m pip install --require-hashes -r /dev/stdin <<'REQUIREMENTS'\n"
        "          zizmor==1.33.1 --hash=sha256:49eb92a95347e7da58c3123e4d5b297dbb6fe8ecc328e9db68df14c08e25e151\n"
        "          REQUIREMENTS\n"
        "          curl http://127.0.0.1:8000/\n"
    ),
    "vendor/acme/exact/composer.json": '{\n    "require": {\n        "acme/other": "3.0.0"\n    }\n}\n',
    "site/node_modules/tool/action.yml": "image: node:24.24.0\n",
    "tests/Integration/fixture.py": 'REFERENCES = ("docker://alpine:3.22",)\n',
    "composer.lock": '{\n    "packages": [\n        {\n            "name": "acme/exact",\n'
                     '            "version": "1.4.0"\n        }\n    ]\n}\n',
}

FORM_PINS = {
    ("composer.json", 4, "1.4.0"),
    (".github/workflows/check.yml", 5, "8.4.13"),
    (".github/workflows/check.yml", 9, "24.24.0"),
    (".github/workflows/check.yml", 13, "2.11.4"),
    (".github/workflows/check.yml", 14, "3.22"),
    (".github/workflows/check.yml", 17, "1.33.1"),
    (".github/workflows/check.yml", 20, "1.33.1"),
}


def pin_list(pins):
    return json.dumps({"pins": [{"name": name, "source": source, "locations": locations}
                                for name, source, locations in pins]})


class PinnedVersions(TestCase):
    def test_finds_each_form_of_pin_outside_the_ignored_and_fixture_folders(self):
        with tempfile.TemporaryDirectory() as folder:
            write(folder, PIN_FORMS)
            pins = WATCH["scan"](Path(folder))
        self.assertEqual({(pin.path, pin.line, pin.version) for pin in pins}, FORM_PINS)

    def test_list_covers_every_pin_of_the_repository(self):
        pinned, findings = WATCH["read_pins"](ROOT)
        self.assertEqual(findings, [])
        versions = {pin.name: pin.version for pin in pinned}
        self.assertEqual(len(versions), len(pinned))
        self.assertEqual({name: versions[name] for name in ("laravel/mcp", "league/oauth2-server")},
                         {"laravel/mcp": "1.4.0", "league/oauth2-server": "9.5.0"})
        self.assertEqual(versions["library/mysql"], "8.4.13")
        self.assertEqual(versions["node"], "24.24.0")
        self.assertEqual(versions["composer/composer"], "2.11.4")
        self.assertEqual(versions["zizmor"], "1.33.1")
        self.assertLessEqual(set(PYTHON_TOOLS), set(versions))

    def test_an_unlisted_moved_or_mixed_pin_fails(self):
        files = {
            "composer.json": '{\n    "require": {\n        "acme/exact": "1.4.0",\n        "acme/new": "2.0.0"\n    }\n}\n',
            "ci.yml": "steps:\n  - tools: composer:2.11.4\n  - tools: composer:2.11.5\n  - node-version: '24.24.0'\n",
            "two.yml": "image: mysql:8.4.13 # node-version: '24.24.0'\n",
        }
        listed = [("acme/exact", "packagist", ["composer.json:2"]),
                  ("composer/composer", "github-releases", ["ci.yml:2", "ci.yml:3"]),
                  ("node", "node", ["ci.yml:4"]), ("library/mysql", "docker-hub", ["two.yml:1"])]
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list(listed)})
            pinned, findings = WATCH["read_pins"](Path(folder))
        verdicts = {(row.element, row.verdict) for row in findings}
        self.assertEqual(verdicts, {
            ("`acme/exact` (Packagist)", "no pin at composer.json:2"),
            ("`acme/new`", "not in .github/pinned-versions.json: composer.json:4"),
            ("`acme/exact`", "not in .github/pinned-versions.json: composer.json:3"),
            ("`composer/composer` (GitHub releases)", "several versions: 2.11.4, 2.11.5"),
            ("`library/mysql` (Docker Hub)", "several pins on two.yml:1"),
        })
        self.assertTrue(all(row.fails for row in findings))
        self.assertEqual([pin.name for pin in pinned], ["node"])

    def test_a_list_entry_without_a_known_source_fails(self):
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {"ci.yml": "- node-version: '24.24.0'\n",
                           ".github/pinned-versions.json": pin_list([("node", "nodejs.org", ["ci.yml:1"])])})
            with self.assertRaisesRegex(ValueError, "Unknown source nodejs.org for node"):
                WATCH["read_pins"](Path(folder))


if __name__ == "__main__":
    main()
