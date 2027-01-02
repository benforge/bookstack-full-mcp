"""Check the weekly dependency watch without the network.

The tests call the pure logic directly. The registry calls go to a local HTTP server.
"""

import datetime
import io
import json
import os
import re
import runpy
import subprocess
import tempfile
import threading
import urllib.parse
import zipfile
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts/dependency-watch.py"
WORKFLOW = ROOT / ".github/workflows/dependency-watch.yml"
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
    """Each pin: its name, its source, its locations and, as an option, the other names of its pins."""
    return json.dumps({"pins": [{"name": name, "source": source, "locations": locations,
                                 **({"aliases": aliases[0]} if aliases else {})}
                                for name, source, locations, *aliases in pins]})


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
                  ("composer/composer", "github-releases", ["ci.yml:2", "ci.yml:3"], ["composer"]),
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

    def test_a_pip_requirement_in_a_command_or_in_a_requirement_list_is_a_pin(self):
        files = {"ci.yml": ("steps:\n"
                            "  - run: python -m pip install --no-deps requests==2.32.3\n"
                            "  - run: |\n"
                            "      pip install --require-hashes -r /dev/stdin <<'REQUIREMENTS'\n"
                            "      requests==2.32.3 --hash=sha256:0123\n"
                            "      REQUIREMENTS\n")}
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list([])})
            pinned, findings = WATCH["read_pins"](Path(folder))
        self.assertEqual(pinned, [])
        self.assertEqual({(row.element, row.version, row.verdict, row.fails) for row in findings}, {
            ("`requests`", "2.32.3", "not in .github/pinned-versions.json: ci.yml:2", True),
            ("`requests`", "2.32.3", "not in .github/pinned-versions.json: ci.yml:5", True),
        })

    def test_a_pip_requirement_with_extras_or_spaces_is_a_pin(self):
        files = {"ci.yml": ("steps:\n"
                            "  - run: python -m pip install requests[socks]==2.32.3\n"
                            "  - run: python -m pip install 'requests == 2.32.3'\n"
                            "  - run: |\n"
                            "      pip install --require-hashes -r /dev/stdin <<'REQUIREMENTS'\n"
                            "      requests[socks]==2.32.3 --hash=sha256:0123\n"
                            "      requests [socks, http2] == 2.32.3 --hash=sha256:4567\n"
                            "      requests===2.32.3 --hash=sha256:89ab\n"
                            "      REQUIREMENTS\n"
                            "      (( status == 0 ))\n"
                            "  - if: steps.count.outputs.total == 1\n")}
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list([])})
            pinned, findings = WATCH["read_pins"](Path(folder))
        self.assertEqual(pinned, [])
        self.assertEqual({(row.element, row.version, row.verdict, row.fails) for row in findings}, {
            ("`requests`", "2.32.3", f"not in .github/pinned-versions.json: ci.yml:{line}", True)
            for line in (2, 3, 6, 7, 8)})

    def test_a_pip_requirement_on_a_continued_line_after_a_general_option_or_in_a_requirement_file_is_a_pin(self):
        files = {"ci.yml": ("steps:\n"
                            "  - run: |\n"
                            "      python -m pip install \\\n"
                            "        'requests == 2.32.3'\n"
                            "      python -m pip --disable-pip-version-check install 'requests == 2.32.3'\n"
                            "      python -m pip --log /tmp/pip.log install --no-deps \\\n"
                            "        --index-url https://pypi.org/simple 'requests [socks] == 2.32.3'\n"),
                 "requirements.txt": "requests == 2.32.3\n",
                 "tools/ci-requirements.txt": "# Tools\nrequests[socks] == 2.32.3 \\\n    --hash=sha256:0123\n"}
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list([])})
            pinned, findings = WATCH["read_pins"](Path(folder))
        self.assertEqual(pinned, [])
        self.assertEqual({(row.element, row.version, row.verdict, row.fails) for row in findings}, {
            ("`requests`", "2.32.3", f"not in .github/pinned-versions.json: {location}", True)
            for location in ("ci.yml:4", "ci.yml:5", "ci.yml:7", "requirements.txt:1", "tools/ci-requirements.txt:2")})

    def test_a_pip_requirement_of_another_form_fails(self):
        files = {"ci.yml": ("steps:\n"
                            "  - run: python -m pip install 'requests (==2.32.3)'\n"
                            "  - run: pip install requests\n"
                            "  - run: pip3 install \"zizmor==${VERSION}\" -r tools.txt\n"
                            "  - run: python -m pip download 'attrs>=25'\n"),
                 "requirements.txt": "requests==2.32.3; python_version < '3.14'\n"}
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list([])})
            pinned, findings = WATCH["read_pins"](Path(folder))
        self.assertEqual(pinned, [])
        self.assertEqual({(row.element, row.version, row.verdict, row.fails) for row in findings}, {
            ("`requests (==2.32.3)`", "—", "unsupported pip requirement at ci.yml:2", True),
            ("`requests`", "—", "unsupported pip requirement at ci.yml:3", True),
            ("`zizmor==${VERSION}`", "—", "unsupported pip requirement at ci.yml:4", True),
            ("`-r tools.txt`", "—", "unsupported pip requirement at ci.yml:4", True),
            ("`attrs>=25`", "—", "unsupported pip requirement at ci.yml:5", True),
            ("`requests==2.32.3; python_version < '3.14'`", "—", "unsupported pip requirement at requirements.txt:1", True),
            ("`requests`", "2.32.3", "not in .github/pinned-versions.json: requirements.txt:1", True),
        })

    def test_a_pip_requirement_after_a_redirection_is_a_pin_and_another_operator_fails(self):
        files = {"ci.yml": ("steps:\n"
                            "  - run: python -m pip install >pip.log 'requests == 2.32.3'\n"
                            "  - run: python -m pip install >pip.log 'requests>=2.32.3'\n"
                            "  - run: python -m pip >pip.log install 2>&1 'requests == 2.32.3'\n"
                            "  - run: pip install &>>pip.log 'requests == 2.32.3' | tee out.txt\n"
                            "  - run: pip install -r <(echo requests) 'attrs>=25'\n"
                            "  - run: pip install < list.txt 'requests == 2.32.3'\n"
                            "  - run: pip install 'requests == 2.32.3' >/dev/null 2>&1 && echo done\n")}
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list([])})
            pinned, findings = WATCH["read_pins"](Path(folder))
        self.assertEqual(pinned, [])
        self.assertEqual({(row.element, row.version, row.verdict, row.fails) for row in findings}, {
            *(("`requests`", "2.32.3", f"not in .github/pinned-versions.json: ci.yml:{line}", True)
              for line in (2, 4, 5, 8)),
            ("`requests>=2.32.3`", "—", "unsupported pip requirement at ci.yml:3", True),
            ("`<(`", "—", "unsupported pip requirement at ci.yml:6", True),
            ("`<`", "—", "unsupported pip requirement at ci.yml:7", True),
        })

    def test_a_listed_line_that_pins_another_name_fails(self):
        files = {"ci.yml": ("steps:\n"
                            "  - run: |\n"
                            "      pip install --require-hashes -r /dev/stdin <<'REQUIREMENTS'\n"
                            "      jsonschema==4.26.0 --hash=sha256:0123\n"
                            "      PyYAML==6.0.3 --hash=sha256:4567\n"
                            "      requests==2.32.3 --hash=sha256:89ab\n"
                            "      typing_extensions==4.16.0 --hash=sha256:cdef\n"
                            "      REQUIREMENTS\n"
                            "  - uses: zizmorcore/zizmor-action@0123456789abcdef0123456789abcdef01234567 # v0.9.2\n"
                            "    with:\n"
                            "      version: 1.33.1\n"
                            "  - name: Start the database\n"
                            "    image: mysql:8.4.13\n"
                            "    tools: composer:2.11.4\n"
                            "  - with:\n"
                            "      version: 1.33.1\n")}
        listed = [("PyYAML", "pypi", ["ci.yml:4"]), ("jsonschema", "pypi", ["ci.yml:5"]),
                  ("attrs", "pypi", ["ci.yml:6"]), ("typing-extensions", "pypi", ["ci.yml:7"]),
                  ("zizmor", "pypi", ["ci.yml:11", "ci.yml:16"], ["zizmorcore/zizmor-action"]),
                  ("library/mysql", "docker-hub", ["ci.yml:13"], ["mysql"]),
                  ("composer/composer", "github-releases", ["ci.yml:14"], ["composer"])]
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {**files, ".github/pinned-versions.json": pin_list(listed)})
            pinned, findings = WATCH["read_pins"](Path(folder))
        self.assertEqual({(row.element, row.verdict, row.fails) for row in findings}, {
            ("`PyYAML` (PyPI)", "other name at ci.yml:4: jsonschema", True),
            ("`jsonschema` (PyPI)", "other name at ci.yml:5: PyYAML", True),
            ("`attrs` (PyPI)", "other name at ci.yml:6: requests", True),
            ("`zizmor` (PyPI)", "other name at ci.yml:16: version", True),
        })
        self.assertEqual({(pin.name, pin.version) for pin in pinned},
                         {("typing-extensions", "4.16.0"), ("library/mysql", "8.4.13"), ("composer/composer", "2.11.4")})

    def test_a_list_entry_without_a_known_source_fails(self):
        with tempfile.TemporaryDirectory() as folder:
            write(folder, {"ci.yml": "- node-version: '24.24.0'\n",
                           ".github/pinned-versions.json": pin_list([("node", "nodejs.org", ["ci.yml:1"])])})
            with self.assertRaisesRegex(ValueError, "Unknown source nodejs.org for node"):
                WATCH["read_pins"](Path(folder))


UTC = datetime.timezone.utc
NOW = datetime.datetime.now(UTC)
DAY = datetime.timedelta(days=1)
JWT_SOURCE = {"type": "git", "url": "https://github.com/lcobucci/jwt.git", "reference": "0" * 40}
HANDLER_SOURCE = {"type": "git", "url": "https://github.com/php-fig/http-server-handler.git", "reference": "1" * 40}
# The shape of GET /repos/lcobucci/jwt/security-advisories on 2027-01-01, with the fields that the check reads.
JWT_ADVISORIES = [
    {"ghsa_id": "GHSA-fj46-qx9r-97pg", "state": "published", "withdrawn_at": None, "vulnerabilities": [
        {"package": {"ecosystem": "composer", "name": "lcobucci/jwt"}, "vulnerable_version_range": "<= 5.6.2"},
        {"package": {"ecosystem": "composer", "name": "lcobucci/jwt"}, "vulnerable_version_range": ">= 5.7.0, < 5.7.1"},
    ]},
    {"ghsa_id": "GHSA-g3gx-p6xp-9gxq", "state": "published", "withdrawn_at": None, "vulnerabilities": [
        {"package": {"ecosystem": "composer", "name": "lcobucci/jwt"}, "vulnerable_version_range": "<= 5.6.1"},
    ]},
]


def stamp(days):
    return (NOW - days * DAY).strftime("%Y-%m-%dT%H:%M:%SZ")


def normalized(version):
    parts = version.removeprefix("v").split(".")
    return ".".join(parts + ["0"] * (4 - len(parts)))


def package(name, version, source):
    return {"name": name, "version": version, "source": source, "type": "library"}


def module_zip(lock=None, installed=None, manifest=True, compression=zipfile.ZIP_STORED):
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w", compression) as archive:
        if manifest:
            archive.writestr("bookstack-full-mcp/composer.json", json.dumps(
                {"name": "benforge/bookstack-full-mcp", "config": {"platform": {"php": "8.3.0"}}}))
        if lock is not None:
            archive.writestr("bookstack-full-mcp/composer.lock", json.dumps({"packages": lock, "packages-dev": []}))
        if installed is not None:
            archive.writestr("bookstack-full-mcp/vendor/composer/installed.json",
                             json.dumps({"packages": installed, "dev": False, "dev-package-names": []}))
        archive.writestr("bookstack-full-mcp/src/Module.php", "<?php\n")
    return buffer.getvalue()


def damaged(data, name, method=None):
    """Damage the first byte of the compressed data of an entry, or give the entry an unknown compression method."""
    data = bytearray(data)
    offset = zipfile.ZipFile(io.BytesIO(bytes(data))).getinfo(name).header_offset
    if method is None:
        start = offset + 30 + int.from_bytes(data[offset + 26:offset + 28], "little") \
            + int.from_bytes(data[offset + 28:offset + 30], "little")
        data[start] = 255
        return bytes(data)
    central = data.find(b"PK\x01\x02")
    while data[central + 46:central + 46 + int.from_bytes(data[central + 28:central + 30], "little")] != name.encode():
        central = data.find(b"PK\x01\x02", central + 1)
    data[central + 10:central + 12] = method.to_bytes(2, "little")
    return bytes(data)


class Registry:
    """The state of the local registries, and the requests that they received."""

    def __init__(self):
        pinned, _ = WATCH["read_pins"](ROOT)
        self.packagist = {pin.name: [(pin.version, 40)] for pin in pinned if pin.source == "packagist"}
        self.pypi = {pin.name: [(pin.version, 40)] for pin in pinned if pin.source == "pypi"}
        # Each tag: its name and the age of its last push in days, None if Docker Hub gives no date.
        self.docker = [("8.4.13", 40), ("8.4", 40), ("8.4.13-oracle", 40), ("9.5.0", 40), ("latest", 40)]
        # Each Node.js release: its version, its age in days (None for a null date) and its security flag.
        self.node = [("24.24.0", 40, False), ("26.1.0", 5, True)]
        self.composer = [("2.11.4", 40, False), ("2.12.0-RC1", 30, True)]
        self.global_advisories, self.repository_advisories, self.packagist_advisories = {}, {}, {}
        self.downloads, self.failures, self.requests = {}, set(), []
        self.release = None
        self.api = ""
        # When it is set, the tag list of Docker Hub gives a next page that is not found.
        self.docker_next = False
        # The number of tags that Docker Hub announces, None for the number of tags that it gives.
        self.docker_count = None
        # The other files of a PyPI release, for each name and version.
        self.pypi_files = {}
        # The Link header of a path, the payload of another path, the fields that replace the fields of the
        # first Docker Hub page (... removes the field), and the version_normalized of a Packagist version.
        self.links, self.pages, self.docker_page, self.normalized = {}, {}, {}, {}

    def set_release(self, data, downloads, url=None):
        self.downloads["/release/bookstack-full-mcp-v9.9.9.zip"] = data
        self.release = {"tag_name": "v9.9.9", "assets": [
            {"name": "release.json", "browser_download_url": f"{downloads}/release/release.json"},
            {"name": "bookstack-full-mcp-v9.9.9.zip",
             "browser_download_url": url or f"{downloads}/release/bookstack-full-mcp-v9.9.9.zip"},
        ]}

    def respond(self, kind, path, query):
        if path in self.failures:
            return 500, {"message": "Server Error"}
        if kind == "downloads":
            return (200, self.downloads[path]) if path in self.downloads else (404, b"")
        if path in self.pages:
            return 200, self.pages[path]
        for pattern, answer in self.routes():
            match = re.fullmatch(pattern, path)
            if match:
                return answer(match, query)
        return 404, {"message": "Not Found"}

    def routes(self):
        return [
            (r"/github/repos/owner/module/releases/latest", lambda m, q: (200, self.release)),
            # Each global advisory: its ID, or the entry as the API gives it.
            (r"/github/advisories", lambda m, q: (200, [
                ghsa if isinstance(ghsa, dict) else {"ghsa_id": ghsa, "withdrawn_at": None}
                for ghsa in self.global_advisories.get((q["ecosystem"][0], q["affects"][0]), [])])),
            (r"/github/repos/([\w.-]+/[\w.-]+)/security-advisories",
             lambda m, q: (200, self.repository_advisories.get(m[1], []))),
            (r"/github/repos/composer/composer/releases", lambda m, q: (200, [
                {"tag_name": tag, "published_at": stamp(days), "draft": False, "prerelease": pre}
                for tag, days, pre in self.composer])),
            (r"/packagist/packages.json", lambda m, q: (200, {
                "packages": [], "metadata-url": "/packagist/p2/%package%.json", "security-advisories": {
                    "metadata": False, "api-url": f"{self.api}/packagist/api/security-advisories/"}})),
            (r"/packagist/api/security-advisories/", lambda m, q: (200, {"advisories": self.packagist_advisories})),
            (r"/packagist/p2/([\w.-]+/[\w.-]+)\.json", self.packagist_versions),
            (r"/docker/v2/namespaces/library/repositories/mysql/tags", lambda m, q: (200, self.docker_tags())),
            (r"/node/index.json", lambda m, q: (200, [
                {"version": f"v{version}", "date": days and stamp(days)[:10], "lts": "Krypton", "security": security}
                for version, days, security in self.node] + [
                {"version": "v24.99.0", "date": stamp(50)[:10], "lts": False, "security": False}])),
            (r"/pypi/pypi/([\w.-]+)/json", self.pypi_versions),
        ]

    def docker_tags(self):
        page = {"count": len(self.docker) if self.docker_count is None else self.docker_count, "previous": None,
                "next": f"{self.api}/docker/next-page" if self.docker_next else None,
                "results": [{"name": name, "last_updated": days and stamp(days), "tag_last_pushed": days and stamp(days)}
                            for name, days in self.docker]}
        page.update(self.docker_page)
        return {key: item for key, item in page.items() if item is not ...}

    def packagist_versions(self, match, query):
        versions = self.packagist.get(match[1])
        if versions is None:
            return 404, {"message": "Not Found"}
        # Each entry: the version, its age in days and its PHP constraint.
        return 200, {"minified": "composer/2.0", "packages": {match[1]: [
            {"name": match[1], "version": version,
             "version_normalized": self.normalized.get((match[1], version), normalized(version)), "time": stamp(days),
             "require": {"php": php[0] if php else "^8.2"}, "type": "library"}
            for version, days, *php in versions]}}

    def pypi_versions(self, match, query):
        versions = self.pypi.get(match[1])
        if versions is None:
            return 404, {"message": "Not Found"}
        return 200, {"info": {"version": versions[-1][0]}, "releases": {
            version: [{"upload_time_iso_8601": stamp(days), "yanked": False}, *self.pypi_files.get((match[1], version), [])]
            for version, days in versions}}


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        self.answer()

    def do_POST(self):
        self.rfile.read(int(self.headers.get("Content-Length", 0)))
        self.answer()

    def answer(self):
        registry, kind = self.server.registry, self.server.kind
        url = urllib.parse.urlsplit(self.path)
        registry.requests.append((kind, self.command, url.path, self.headers.get("Authorization")))
        status, payload = registry.respond(kind, url.path, urllib.parse.parse_qs(url.query))
        data = payload if isinstance(payload, bytes) else json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        # A list gives a Link field for each of its values.
        links = registry.links.get(url.path, [])
        for link in [links] if isinstance(links, str) else links:
            self.send_header("Link", link)
        self.end_headers()
        self.wfile.write(data)


class LocalRegistries(TestCase):
    """Run the whole check against local registries. A closed proxy blocks any other request."""

    def setUp(self):
        self.registry = Registry()
        self.urls = {}
        for kind in ("api", "downloads"):
            server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
            server.registry, server.kind = self.registry, kind
            threading.Thread(target=server.serve_forever, daemon=True).start()
            self.addCleanup(server.server_close)
            self.addCleanup(server.shutdown)
            self.urls[kind] = f"http://127.0.0.1:{server.server_address[1]}"
        self.registry.api = self.urls["api"]
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = Path(folder.name)
        write(self.folder, {"composer/config.json": json.dumps({
            "repositories": [{"type": "composer", "url": f"{self.urls['api']}/packagist"}, {"packagist.org": False}],
            "config": {"secure-http": False}})})
        # The module ZIP and composer.json require PHP 8.3: lcobucci/jwt 5.7.2 is the latest release, not the
        # latest installable one. It is 3 days old, so the default run has no finding.
        self.registry.packagist.update({"lcobucci/jwt": [("5.6.2", 40), ("5.6.3", 2), ("5.7.2", 3, "~8.4.0")],
                                        "psr/http-server-handler": [("1.0.2", 400)]})
        self.use_release([package("lcobucci/jwt", "5.6.3", JWT_SOURCE)])

    def use_release(self, lock=None, installed=None, manifest=True):
        self.registry.set_release(module_zip(lock, installed, manifest), self.urls["downloads"])

    def run_check(self, **variables):
        api = self.urls["api"]
        env = {name: value for name, value in os.environ.items() if name not in ("GH_TOKEN", "ZIP")}
        summary = self.folder / "summary.md"
        summary.write_text("Previous entry\n", encoding="utf-8")
        env.update({
            "GITHUB_API_URL": f"{api}/github", "PACKAGIST_URL": f"{api}/packagist", "DOCKER_HUB_URL": f"{api}/docker",
            "NODE_DIST_URL": f"{api}/node", "PYPI_URL": f"{api}/pypi", "GITHUB_REPOSITORY": "owner/module",
            "GITHUB_STEP_SUMMARY": str(summary), "COMPOSER_HOME": str(self.folder / "composer"),
            "COMPOSER_CACHE_DIR": str(self.folder / "cache"), "HTTPS_PROXY": "http://127.0.0.1:9",
            "HTTP_PROXY": "http://127.0.0.1:9", "https_proxy": "http://127.0.0.1:9",
            "http_proxy": "http://127.0.0.1:9", "NO_PROXY": "127.0.0.1", "no_proxy": "127.0.0.1", **variables,
        })
        result = subprocess.run(["python3", SCRIPT], env=env, capture_output=True, text=True, timeout=120, check=False)
        self.assertEqual(summary.read_text(encoding="utf-8"), "Previous entry\n" + result.stdout)
        self.assertIn("| Element | Version | Latest | Advisory | Verdict |\n", result.stdout)
        rows = {}
        for line in result.stdout.splitlines():
            cells = [cell.strip() for cell in line.strip("|").split(" | ")]
            if line.startswith("| ") and len(cells) == 5 and cells[0] not in ("Element", "---"):
                rows[cells[0]] = tuple(cells[1:])
        return result, rows

    def test_the_latest_release_zip_fails_on_an_advisory_of_the_source_repository(self):
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE),
                          package("psr/http-server-handler", "1.0.2", HANDLER_SOURCE)])
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"],
                         ("5.6.2", "5.7.2", "GHSA-fj46-qx9r-97pg",
                          "vulnerable; new version under 7 days; latest installable: 5.6.3"))
        self.assertEqual(rows["`psr/http-server-handler` (ZIP v9.9.9)"], ("1.0.2", "1.0.2", "none", "up to date"))
        paths = {path for _, _, path, _ in self.registry.requests}
        self.assertLessEqual({"/github/repos/lcobucci/jwt/security-advisories", "/packagist/api/security-advisories/",
                              "/github/repos/php-fig/http-server-handler/security-advisories",
                              "/github/advisories"}, paths)
        self.assertIn("1 finding(s).", result.stdout)

    def test_a_zip_input_replaces_the_release_and_reads_packagist_and_global_advisories(self):
        self.registry.downloads["/trial/trial.zip"] = module_zip([
            package("lcobucci/jwt", "5.6.3", JWT_SOURCE), package("psr/http-server-handler", "v1.0.2", HANDLER_SOURCE)])
        self.registry.global_advisories[("composer", "lcobucci/jwt@5.6.3")] = ["GHSA-aaaa-bbbb-cccc"]
        self.registry.global_advisories[("composer", "laravel/mcp@1.4.0")] = ["GHSA-dddd-eeee-ffff"]
        self.registry.packagist_advisories["psr/http-server-handler"] = [{
            "advisoryId": "PKSA-1234-5678-9abc", "packageName": "psr/http-server-handler", "affectedVersions": "<1.0.3",
            "title": "Fixture advisory", "cve": "CVE-2027-0001", "link": "https://example.test/advisory",
            "reportedAt": "2027-01-01 00:00:00", "sources": [{"name": "FriendsOfPHP", "remoteId": "fixture"}],
            "severity": "high"}]
        result, rows = self.run_check(ZIP=f"{self.urls['downloads']}/trial/trial.zip")
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP trial.zip)"][1:],
                         ("5.7.2", "GHSA-aaaa-bbbb-cccc", "vulnerable; up to date; latest installable: 5.6.3"))
        self.assertEqual(rows["`psr/http-server-handler` (ZIP trial.zip)"][2:], ("CVE-2027-0001", "vulnerable; up to date"))
        self.assertEqual(rows["`laravel/mcp` (Packagist)"], ("1.4.0", "1.4.0", "GHSA-dddd-eeee-ffff", "vulnerable; up to date"))
        self.assertNotIn("/github/repos/owner/module/releases/latest", {path for _, _, path, _ in self.registry.requests})

    def test_an_abandoned_package_fails_without_a_vulnerable_verdict(self):
        self.use_release([{**package("psr/http-server-handler", "1.0.2", HANDLER_SOURCE), "abandoned": "acme/handler"}])
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`psr/http-server-handler` (ZIP v9.9.9)"],
                         ("1.0.2", "1.0.2", "abandoned, use acme/handler", "abandoned; up to date"))

    def test_a_zip_without_a_lock_uses_the_installed_packages(self):
        self.use_release(installed=[package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2:],
                         ("GHSA-fj46-qx9r-97pg", "vulnerable; new version under 7 days; latest installable: 5.6.3"))

    def test_a_zip_without_a_package_list_or_a_url_fails(self):
        self.use_release()
        cases = [({}, "error: The ZIP has neither composer.lock nor vendor/composer/installed.json"),
                 ({"ZIP": "file:///etc/hostname"}, "error: Expected an http or https URL for the ZIP")]
        for variables, verdict in cases:
            with self.subTest(variables=variables):
                result, rows = self.run_check(**variables)
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertEqual(rows["Module ZIP"], ("—", "—", "—", verdict))

    def test_main_reports_zizmor_behind_and_fails_after_seven_days(self):
        for days, code, verdict in [(3, 0, "new version under 7 days"), (10, 1, "outdated")]:
            with self.subTest(days=days):
                self.registry.pypi["zizmor"] = [("1.33.1", 40), ("1.34.0", days), ("1.35.0rc1", 1)]
                result, rows = self.run_check()
                self.assertEqual(result.returncode, code, result.stdout + result.stderr)
                self.assertEqual(rows["`zizmor` (PyPI)"], ("1.33.1", "1.34.0", "none", verdict))

    def test_each_source_of_the_pinned_versions(self):
        self.registry.docker.append(("8.4.13.1", 10))
        self.registry.node.append(("24.25.0", 8, True))
        self.registry.composer.append(("2.11.5", 1, False))
        self.registry.global_advisories[("pip", "PyYAML@6.0.3")] = ["GHSA-1111-2222-3333"]
        self.registry.packagist["laravel/mcp"].append(("2.0.0", 30, ">=8.4"))
        self.registry.packagist["league/oauth2-server"].append(("9.6.0", 30, "^8.1"))
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`library/mysql` (Docker Hub)"], ("8.4.13", "8.4.13.1", "not checked", "outdated"))
        self.assertEqual(rows["`node` (Node.js)"],
                         ("24.24.0", "24.25.0", "security release 24.25.0", "vulnerable; outdated"))
        self.assertEqual(rows["`composer/composer` (GitHub releases)"],
                         ("2.11.4", "2.11.5", "none", "new version under 7 days"))
        self.assertEqual(rows["`PyYAML` (PyPI)"], ("6.0.3", "6.0.3", "GHSA-1111-2222-3333", "vulnerable; up to date"))
        self.assertEqual(rows["`laravel/mcp` (Packagist)"],
                         ("1.4.0", "2.0.0", "none", "up to date; latest installable: 1.4.0"))
        self.assertEqual(rows["`league/oauth2-server` (Packagist)"], ("9.5.0", "9.6.0", "none", "outdated"))
        self.assertIn("4 finding(s).", result.stdout)

    def test_a_docker_tag_fails_seven_days_after_its_push(self):
        for days, code, verdict in [(1, 0, "new version under 7 days"), (7, 1, "outdated")]:
            with self.subTest(days=days):
                self.registry.docker = [("8.4.13", 30), ("8.4.14", days)]
                result, rows = self.run_check()
                self.assertEqual(result.returncode, code, result.stdout + result.stderr)
                self.assertEqual(rows["`library/mysql` (Docker Hub)"], ("8.4.13", "8.4.14", "not checked", verdict))

    def test_a_docker_tag_without_a_date_is_an_incomplete_check(self):
        self.registry.docker = [("8.4.13", 30), ("8.4.14", None)]
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`library/mysql` (Docker Hub)"][3], "error: no release date for 8.4.14")

    def test_a_source_without_the_current_version_is_an_incomplete_check(self):
        self.registry.docker, self.registry.node = [], []
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        for element, version in [("`library/mysql` (Docker Hub)", "8.4.13"), ("`node` (Node.js)", "24.24.0")]:
            with self.subTest(element=element):
                self.assertEqual((rows[element][1], rows[element][3]), ("—", f"error: the source does not list {version}"))

    def test_a_packagist_source_without_the_current_version_is_an_incomplete_check(self):
        self.registry.packagist["laravel/mcp"] = [("1.3.0", 40), ("2.0.0", 30, ">=8.4")]
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        # The row keeps the latest release that the source gives.
        self.assertEqual(rows["`laravel/mcp` (Packagist)"][1:],
                         ("2.0.0", "none", "latest installable: 1.3.0; error: the source does not list 1.4.0"))

    def test_a_release_that_the_lowest_php_cannot_install_shows_without_a_failure(self):
        for days in (3, 30):
            with self.subTest(days=days):
                self.registry.packagist["laravel/mcp"] = [("1.4.0", 40), ("1.5.0", days, ">=8.4"), ("2.0.0", days, ">=8.4")]
                result, rows = self.run_check()
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(rows["`laravel/mcp` (Packagist)"],
                                 ("1.4.0", "2.0.0", "none", "up to date; latest installable: 1.4.0"))

    def test_the_7_days_count_from_the_latest_installable_release(self):
        for days, code, verdict in [(3, 0, "new version under 7 days"), (7, 1, "outdated")]:
            with self.subTest(days=days):
                self.registry.packagist["laravel/mcp"] = [("1.4.0", 40), ("1.5.0", days), ("2.0.0", 30, ">=8.4")]
                result, rows = self.run_check()
                self.assertEqual(result.returncode, code, result.stdout + result.stderr)
                self.assertEqual(rows["`laravel/mcp` (Packagist)"],
                                 ("1.4.0", "2.0.0", "none", f"{verdict}; latest installable: 1.5.0"))

    def test_a_zip_package_at_its_latest_installable_release_passes(self):
        self.registry.packagist["lcobucci/jwt"] = [("5.6.2", 40), ("5.6.3", 20), ("5.7.2", 10, "~8.4.0")]
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"],
                         ("5.6.3", "5.7.2", "none", "up to date; latest installable: 5.6.3"))
        self.assertIn("No finding.", result.stdout)

    def test_an_advisory_fails_whatever_the_latest_installable_release(self):
        self.registry.packagist["lcobucci/jwt"] = [("5.6.2", 40), ("5.6.3", 20), ("5.7.2", 10, "~8.4.0")]
        self.registry.global_advisories[("composer", "lcobucci/jwt@5.6.3")] = ["GHSA-1111-2222-3333"]
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"],
                         ("5.6.3", "5.7.2", "GHSA-1111-2222-3333", "vulnerable; up to date; latest installable: 5.6.3"))
        self.assertIn("1 finding(s).", result.stdout)

    def test_the_source_repository_comes_from_the_dist_url_or_the_check_is_incomplete(self):
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        cases = [("https://api.github.com/repos/lcobucci/jwt/zipball/example", "GHSA-fj46-qx9r-97pg",
                  "vulnerable; new version under 7 days; latest installable: 5.6.3"),
                 ("https://example.test/lcobucci-jwt-5.6.2.zip", "—", "new version under 7 days; "
                  "latest installable: 5.6.3; error: no GitHub repository for the advisories of lcobucci/jwt")]
        for url, advisory, verdict in cases:
            with self.subTest(url=url):
                item = {key: value for key, value in package("lcobucci/jwt", "5.6.2", None).items() if key != "source"}
                self.use_release([{**item, "dist": {"type": "zip", "url": url, "reference": "example"}}])
                result, rows = self.run_check()
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"], ("5.6.2", "5.7.2", advisory, verdict))
        self.assertIn("\nIncomplete check: 1 row(s) with a source error.\n", result.stdout)

    def test_an_advisory_stays_in_the_report_when_another_source_fails(self):
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        self.registry.failures.add("/github/advisories")
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        version, latest, advisory, verdict = rows["`lcobucci/jwt` (ZIP v9.9.9)"]
        self.assertEqual((version, latest, advisory), ("5.6.2", "5.7.2", "GHSA-fj46-qx9r-97pg"))
        self.assertRegex(verdict, r"^vulnerable; new version under 7 days; latest installable: 5\.6\.3; "
                                  r"error: HTTP 500 from "
                                  rf"{re.escape(self.urls['api'])}/github/advisories\?")
        self.assertRegex(result.stdout, r"\nIncomplete check: \d+ row\(s\) with a source error\.\n")

    def test_a_composer_audit_failure_keeps_the_rows_of_the_zip(self):
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        self.registry.failures.add("/packagist/api/security-advisories/")
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertNotIn("Module ZIP", rows)
        version, latest, advisory, verdict = rows["`lcobucci/jwt` (ZIP v9.9.9)"]
        self.assertEqual((version, latest, advisory), ("5.6.2", "5.7.2", "GHSA-fj46-qx9r-97pg"))
        self.assertRegex(verdict, r"^vulnerable; new version under 7 days; latest installable: 5\.6\.3; "
                                  r"error: composer audit failed with exit code [1-9]")

    def test_the_token_goes_to_the_github_api_only(self):
        result, _ = self.run_check(GH_TOKEN="fixture-token")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        for kind, method, path, authorization in self.registry.requests:
            with self.subTest(kind=kind, path=path):
                github = kind == "api" and path.startswith("/github/")
                self.assertEqual(authorization, "Bearer fixture-token" if github else None)
        self.assertIn(("downloads", "GET", "/release/bookstack-full-mcp-v9.9.9.zip", None), self.registry.requests)

    def test_a_registry_failure_fails_its_row_only(self):
        self.registry.failures.add("/pypi/pypi/attrs/json")
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows["`attrs` (PyPI)"][3], f"error: HTTP 500 from {self.urls['api']}/pypi/pypi/attrs/json")
        self.assertEqual(rows["`zizmor` (PyPI)"][3], "up to date")
        self.registry.failures.clear()
        self.assertIn("No finding.", self.run_check()[0].stdout)

    def assertIncomplete(self, result, rows=1):
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertNotIn("No finding.", result.stdout)
        self.assertIn(f"\nIncomplete check: {rows} row(s) with a source error.\n", result.stdout)

    def test_an_advisory_stays_when_another_repository_of_the_package_fails(self):
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        for mirror in ("vendor/mirror", "aaa/mirror"):
            with self.subTest(mirror=mirror):
                self.registry.failures = {f"/github/repos/{mirror}/security-advisories"}
                self.use_release([{**package("lcobucci/jwt", "5.6.2", JWT_SOURCE),
                                   "support": {"source": f"https://github.com/{mirror}/tree/main"}}])
                result, rows = self.run_check()
                self.assertIncomplete(result)
                version, latest, advisory, verdict = rows["`lcobucci/jwt` (ZIP v9.9.9)"]
                self.assertEqual((version, latest, advisory), ("5.6.2", "5.7.2", "GHSA-fj46-qx9r-97pg"))
                self.assertRegex(verdict, r"^vulnerable; new version under 7 days; latest installable: 5\.6\.3; "
                                          rf"error: HTTP 500 from {re.escape(self.urls['api'])}/github/repos/"
                                          rf"{re.escape(mirror)}/security-advisories\?")

    def test_an_advisory_stays_when_another_advisory_gives_no_version_range(self):
        other = {**JWT_ADVISORIES[1], "vulnerabilities": [{"package": {"ecosystem": "composer", "name": "lcobucci/jwt"}}]}
        self.registry.repository_advisories["lcobucci/jwt"] = [JWT_ADVISORIES[0], other]
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2:], (
            "GHSA-fj46-qx9r-97pg", "vulnerable; new version under 7 days; latest installable: 5.6.3; "
            "error: advisories of lcobucci/jwt: GHSA-g3gx-p6xp-9gxq: no version range for lcobucci/jwt"))

    def test_an_advisory_without_its_affected_versions_is_an_incomplete_check(self):
        advisory = {key: value for key, value in JWT_ADVISORIES[0].items() if key != "vulnerabilities"}
        cases = [advisory, {**advisory, "vulnerabilities": []}, {**advisory, "vulnerabilities": [{"package": None}]}]
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        for item in cases:
            with self.subTest(item=item):
                self.registry.repository_advisories["lcobucci/jwt"] = [item]
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2:], (
                    "—", "new version under 7 days; latest installable: 5.6.3; "
                    "error: advisories of lcobucci/jwt: GHSA-fj46-qx9r-97pg: no affected package"))

    def test_a_node_release_without_a_date_keeps_the_table_and_the_advisories_of_the_zip(self):
        self.registry.node[0] = ("24.24.0", None, False)
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2], "GHSA-fj46-qx9r-97pg")
        # The release list is incomplete: it proves neither the verdict nor the security releases.
        self.assertEqual(rows["`node` (Node.js)"], ("24.24.0", "24.24.0", "—", "error: invalid date None for 24.24.0"))

    def test_the_7_days_count_from_the_date_of_the_latest_installable_release_only(self):
        for days, code, verdict in [(1, 0, "new version under 7 days"), (7, 1, "outdated")]:
            with self.subTest(days=days):
                self.registry.packagist["laravel/mcp"] = [("1.4.0", 40), ("1.5.0", 30, ">=8.4"), ("1.6.0", days),
                                                          ("2.0.0", 30, ">=8.4")]
                result, rows = self.run_check()
                self.assertEqual(result.returncode, code, result.stdout + result.stderr)
                self.assertEqual(rows["`laravel/mcp` (Packagist)"],
                                 ("1.4.0", "2.0.0", "none", f"{verdict}; latest installable: 1.6.0"))

    def test_a_zip_without_a_package_is_an_incomplete_check(self):
        cases = [({}, "error: the ZIP lists no package"),
                 ({"manifest": False}, "error: the ZIP lists no package; error: The ZIP has no composer.json; "
                                       "error: composer outdated failed with exit code ")]
        for options, verdict in cases:
            with self.subTest(options=options):
                self.use_release([], **options)
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["Module ZIP"][:3], ("—", "—", "—"))
                self.assertTrue(rows["Module ZIP"][3].startswith(verdict), rows["Module ZIP"][3])

    def test_a_docker_tag_without_a_date_shows_with_a_proven_delay(self):
        self.registry.docker = [("8.4.13", 30), ("8.4.14", 10), ("8.4.15", None)]
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`library/mysql` (Docker Hub)"],
                         ("8.4.13", "8.4.15", "not checked", "outdated; error: no release date for 8.4.15"))

    def test_a_failed_page_keeps_the_tags_of_the_pages_before(self):
        self.registry.docker = [("8.4.13", 30), ("8.4.14", 10)]
        self.registry.docker_next = True
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`library/mysql` (Docker Hub)"][:3], ("8.4.13", "8.4.14", "not checked"))
        self.assertEqual(rows["`library/mysql` (Docker Hub)"][3],
                         f"outdated; error: HTTP 404 from {self.urls['api']}/docker/next-page")

    def test_a_global_advisory_without_an_id_keeps_the_other_advisories(self):
        self.registry.global_advisories[("pip", "PyYAML@6.0.3")] = ["GHSA-1111-2222-3333", {"withdrawn_at": None}]
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`PyYAML` (PyPI)"], ("6.0.3", "6.0.3", "GHSA-1111-2222-3333",
                                                   "vulnerable; up to date; error: global advisories: no valid ghsa_id"))

    def test_a_zip_package_without_a_name_keeps_the_other_packages(self):
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE), {"version": "1.0.0", "type": "library"}])
        self.registry.repository_advisories["lcobucci/jwt"] = JWT_ADVISORIES
        result, rows = self.run_check()
        # Composer refuses the lock too: the row of lcobucci/jwt keeps its advisory and gives the Composer errors.
        self.assertIncomplete(result, rows=2)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2], "GHSA-fj46-qx9r-97pg")
        self.assertRegex(rows["`lcobucci/jwt` (ZIP v9.9.9)"][3], r"^vulnerable; error: composer outdated failed .*"
                                                                 r"; error: composer audit failed ")
        self.assertEqual(rows["Package (ZIP v9.9.9)"], ("—", "—", "—", "error: no valid name"))

    def test_a_release_asset_url_that_is_not_http_fails(self):
        self.registry.set_release(module_zip([]), self.urls["downloads"], "file:///etc/hostname")
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["Module ZIP"], ("—", "—", "—", "error: Expected an http or https URL for the ZIP"))

    def test_an_advisory_with_an_invalid_identity_is_an_incomplete_check(self):
        first = JWT_ADVISORIES[0]
        unknown = [{**item, "package": {"name": "lcobucci/jwt"}} for item in first["vulnerabilities"]]
        future = stamp(-30)
        cases = [({**first, "vulnerabilities": unknown}, "GHSA-fj46-qx9r-97pg: no valid ecosystem"),
                 ({**first, "withdrawn_at": "invalid"}, "GHSA-fj46-qx9r-97pg: invalid withdrawn_at 'invalid'"),
                 ({**first, "withdrawn_at": future}, f"GHSA-fj46-qx9r-97pg: invalid withdrawn_at '{future}'"),
                 ({**first, "ghsa_id": ""}, "invalid ghsa_id ''")]
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        for item, error in cases:
            with self.subTest(error=error):
                self.registry.repository_advisories["lcobucci/jwt"] = [item]
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2:], (
                    "—", f"new version under 7 days; latest installable: 5.6.3; error: advisories of lcobucci/jwt: {error}"))
        self.registry.repository_advisories.clear()
        cases = [({"ghsa_id": "", "withdrawn_at": None}, "invalid ghsa_id ''"),
                 ({"ghsa_id": "GHSA-1111-2222-3333", "withdrawn_at": "invalid"},
                  "GHSA-1111-2222-3333: invalid withdrawn_at 'invalid'")]
        for item, error in cases:
            with self.subTest(error=error):
                self.registry.global_advisories[("pip", "PyYAML@6.0.3")] = [item]
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["`PyYAML` (PyPI)"],
                                 ("6.0.3", "6.0.3", "—", f"up to date; error: global advisories: {error}"))

    def test_a_zip_that_does_not_decompress_keeps_the_table_and_the_pinned_versions(self):
        data = module_zip([package("lcobucci/jwt", "5.6.3", JWT_SOURCE)], compression=zipfile.ZIP_DEFLATED)
        self.registry.docker.append(("8.4.14", 10))
        cases = [(damaged(data, "bookstack-full-mcp/composer.lock"), r"error: Error -3 while decompressing data"),
                 (damaged(data, "bookstack-full-mcp/composer.lock", method=99),
                  r"error: That compression method is not supported")]
        for archive, verdict in cases:
            with self.subTest(verdict=verdict):
                self.registry.set_release(archive, self.urls["downloads"])
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertRegex(rows["Module ZIP"][3], f"^{verdict}")
                self.assertEqual(rows["`library/mysql` (Docker Hub)"], ("8.4.13", "8.4.14", "not checked", "outdated"))
                self.assertIn("\n2 finding(s).\n", result.stdout)

    def test_invalid_node_and_pypi_data_keeps_the_newer_version_and_its_delay(self):
        node = list(self.registry.node)
        cases = [("node", node + [("24.25.x", 30, True)], "`node` (Node.js)",
                  ("24.24.0", "24.24.0", "—", "error: invalid version 'v24.25.x'")),
                 ("node", node + [("24.25.0", 10, None)], "`node` (Node.js)",
                  ("24.24.0", "24.25.0", "—", "outdated; error: no valid security for 24.25.0")),
                 ("pypi", [("6.0.3", 40), ("6.0.5", 15)], "`PyYAML` (PyPI)",
                  ("6.0.3", "6.0.5", "none", "outdated; error: no valid yanked for 6.0.5; invalid date None for 6.0.5"))]
        self.registry.pypi_files[("PyYAML", "6.0.5")] = [{}]
        for source, releases, element, expected in cases:
            with self.subTest(releases=releases):
                self.registry.node = releases if source == "node" else node
                self.registry.pypi["PyYAML"] = releases if source == "pypi" else [("6.0.3", 40)]
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows[element], expected)

    def test_an_incomplete_docker_tag_list_keeps_the_newer_tag_and_its_delay(self):
        self.registry.docker_count = len(self.registry.docker) + 1
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`library/mysql` (Docker Hub)"],
                         ("8.4.13", "8.4.13", "not checked", "error: the pages give 5 of 6 results"))
        self.registry.docker_count, self.registry.docker, self.registry.docker_next = None, [("8.4.14", 10)], True
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`library/mysql` (Docker Hub)"], (
            "8.4.13", "8.4.14", "not checked", f"outdated; error: HTTP 404 from {self.urls['api']}/docker/next-page; "
                                               "error: the source does not list 8.4.13"))

    def test_a_release_without_a_valid_tag_keeps_its_zip_and_is_an_incomplete_check(self):
        for tag in (None, "", "latest"):
            with self.subTest(tag=tag):
                self.registry.release["tag_name"] = tag
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["Module ZIP"], ("—", "—", "—", f"error: the latest release has no valid tag_name: {tag!r}"))
                self.assertEqual(rows["`lcobucci/jwt` (ZIP bookstack-full-mcp-v9.9.9.zip)"],
                                 ("5.6.3", "5.7.2", "none", "up to date; latest installable: 5.6.3"))

    def test_a_docker_date_in_the_future_is_an_incomplete_check(self):
        self.registry.docker.append(("8.4.14", -30))
        result, rows = self.run_check()
        self.assertIncomplete(result)
        version, latest, advisory, verdict = rows["`library/mysql` (Docker Hub)"]
        self.assertEqual((version, latest, advisory), ("8.4.13", "8.4.14", "not checked"))
        self.assertRegex(verdict, r"^error: future date '[^']+' for 8\.4\.14$")

    def test_an_advisory_identity_without_its_format_is_an_incomplete_check(self):
        first = JWT_ADVISORIES[0]

        def targets(package, ranges=None):
            return [{**item, "package": {**item["package"], **package},
                     **({"vulnerable_version_range": ranges} if ranges else {})} for item in first["vulnerabilities"]]

        unknown = {key: item for key, item in first.items() if key != "withdrawn_at"}
        cases = [({**first, "vulnerabilities": targets({"ecosystem": " "})}, "invalid ecosystem ' '"),
                 ({**first, "vulnerabilities": targets({"ecosystem": "Composer"})}, "invalid ecosystem 'Composer'"),
                 ({**first, "vulnerabilities": targets({"name": "lcobucci/jwt "})}, "invalid package name 'lcobucci/jwt '"),
                 ({**unknown, "vulnerabilities": targets({}, "< 5.6.2")}, "no withdrawn_at")]
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        for item, error in cases:
            with self.subTest(error=error):
                self.registry.repository_advisories["lcobucci/jwt"] = [item]
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2:], (
                    "—", "new version under 7 days; latest installable: 5.6.3; "
                         f"error: advisories of lcobucci/jwt: GHSA-fj46-qx9r-97pg: {error}"))
        self.registry.repository_advisories.clear()
        self.registry.global_advisories[("pip", "PyYAML@6.0.3")] = [{"ghsa_id": "GHSA-1111-2222-3333"}]
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`PyYAML` (PyPI)"], (
            "6.0.3", "6.0.3", "—", "up to date; error: global advisories: GHSA-1111-2222-3333: no withdrawn_at"))

    def test_a_github_link_header_that_the_check_cannot_read_is_an_incomplete_check(self):
        page = f"{self.urls['api']}/github/page2"
        advisories, jwt = "/github/repos/lcobucci/jwt/security-advisories", "`lcobucci/jwt` (ZIP v9.9.9)"
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        self.registry.pages["/github/page2"] = JWT_ADVISORIES
        # The Link header of GitHub gives the next page and the last page.
        self.registry.links[advisories] = f'<{page}>; rel="next", <{page}>; rel="last"'
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(rows[jwt][2], "GHSA-fj46-qx9r-97pg")
        self.assertNotIn("Incomplete check", result.stdout)
        for link in (f'<{page}>; rel="next', f"<{page}>; rel=next"):
            for first in ([], JWT_ADVISORIES[:1]):
                with self.subTest(link=link, first=first):
                    self.registry.requests.clear()
                    self.registry.links = {advisories: link}
                    self.registry.repository_advisories["lcobucci/jwt"] = first
                    result, rows = self.run_check()
                    self.assertIncomplete(result)
                    self.assertEqual(rows[jwt][2], "GHSA-fj46-qx9r-97pg" if first else "—")
                    self.assertIn("error: unknown Link header", rows[jwt][3])
                    self.assertNotIn("/github/page2", {path for _, _, path, _ in self.registry.requests})
        # The same reader gives the global advisories and the GitHub releases.
        self.registry.repository_advisories.clear()
        self.registry.global_advisories[("pip", "PyYAML@6.0.3")] = ["GHSA-1111-2222-3333"]
        link = f'<{page}>; rel="next'
        for path, element, expected in [
                ("/github/advisories", "`PyYAML` (PyPI)", r"^GHSA-1111-2222-3333 \| vulnerable; up to date; "
                                                          r"error: unknown Link header "),
                ("/github/repos/composer/composer/releases", "`composer/composer` (GitHub releases)",
                 r"^[^|]+ \| error: unknown Link header ")]:
            with self.subTest(path=path):
                self.registry.links = {path: link}
                result, rows = self.run_check()
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertRegex(" | ".join(rows[element][2:]), expected)
                self.assertRegex(result.stdout, r"\nIncomplete check: \d+ row\(s\) with a source error\.\n")

    def test_docker_hub_metadata_that_changes_or_ends_without_next_is_an_incomplete_check(self):
        tags = list(self.registry.docker)
        last = {"count": 6, "next": None, "results": [{"name": "8.4.11", "last_updated": stamp(40),
                                                       "tag_last_pushed": stamp(40)}]}
        self.registry.pages["/docker/page2"] = last
        cases = [({"count": 7, "next": f"{self.urls['api']}/docker/page2"}, [],
                  ("8.4.13", "8.4.13", "not checked", "error: the count changes from 7 to 6 between the pages")),
                 ({"next": ...}, [], ("8.4.13", "8.4.13", "not checked", "error: no valid next")),
                 ({}, [("", 40)], ("8.4.13", "8.4.13", "not checked", "error: invalid name ''")),
                 # The tags of a page stay when its metadata is not valid.
                 ({"count": ...}, [("8.4.14", 10)], ("8.4.13", "8.4.14", "not checked", "outdated; error: no valid count"))]
        for page, extra, expected in cases:
            with self.subTest(page=page, extra=extra):
                self.registry.docker_page, self.registry.docker = page, tags + extra
                result, rows = self.run_check()
                self.assertIncomplete(result)
                self.assertEqual(rows["`library/mysql` (Docker Hub)"], expected)

    def test_a_packagist_entry_whose_two_versions_differ_is_an_incomplete_check(self):
        self.registry.packagist["laravel/mcp"].append(("1.5.0", 10))
        self.registry.normalized.update({("laravel/mcp", "1.5.0"): "1.4.0.0", ("lcobucci/jwt", "5.6.3"): "5.6.2.0"})
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertRegex(result.stdout, r"\nIncomplete check: \d+ row\(s\) with a source error\.\n")
        for element, version, normalized in [("`laravel/mcp` (Packagist)", "1.5.0", "1.4.0.0"),
                                             ("`lcobucci/jwt` (ZIP v9.9.9)", "5.6.3", "5.6.2.0")]:
            with self.subTest(element=element):
                verdict = rows[element][3]
                self.assertIn(f"error: version '{version}' does not match version_normalized '{normalized}'", verdict)
                self.assertNotIn("up to date", verdict)

    def test_a_release_tag_that_differs_from_the_version_of_the_zip_name_is_an_incomplete_check(self):
        self.registry.release["tag_name"] = "v9.9.8"
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["Module ZIP"], ("—", "—", "—", "error: the tag 'v9.9.8' of the latest release does not "
                                                              "match the ZIP bookstack-full-mcp-v9.9.9.zip"))
        self.assertEqual(rows["`lcobucci/jwt` (ZIP bookstack-full-mcp-v9.9.9.zip)"],
                         ("5.6.3", "5.7.2", "none", "up to date; latest installable: 5.6.3"))

    def test_each_link_field_of_a_github_page_gives_its_next_page(self):
        page = f"{self.urls['api']}/github/page2"
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        release = {"tag_name": "2.11.5", "draft": False, "prerelease": False, "published_at": stamp(30)}
        cases = [("/github/repos/lcobucci/jwt/security-advisories", JWT_ADVISORIES, "`lcobucci/jwt` (ZIP v9.9.9)", 2,
                  "GHSA-fj46-qx9r-97pg"),
                 ("/github/advisories", JWT_ADVISORIES[:1], "`PyYAML` (PyPI)", 2, "GHSA-fj46-qx9r-97pg"),
                 ("/github/repos/composer/composer/releases", [release], "`composer/composer` (GitHub releases)", 1,
                  "2.11.5")]
        for path, second, element, column, expected in cases:
            with self.subTest(path=path):
                self.registry.requests.clear()
                # GitHub can give the relations of the Link header in two fields.
                self.registry.links = {path: [f'<{page}>; rel="last"', f'<{page}>; rel="next"']}
                self.registry.pages = {"/github/page2": second}
                result, rows = self.run_check()
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertNotIn("Incomplete check", result.stdout)
                self.assertIn(expected, rows[element][column])
                self.assertIn("/github/page2", {path for _, _, path, _ in self.registry.requests})

    def test_a_stable_packagist_version_with_an_unstable_version_normalized_is_an_incomplete_check(self):
        self.registry.packagist["laravel/mcp"].append(("1.5.0", 10))
        self.registry.packagist["lcobucci/jwt"].append(("5.6.4", 10))
        self.registry.normalized.update({("laravel/mcp", "1.5.0"): "1.5.0.0-beta1",
                                         ("lcobucci/jwt", "5.6.4"): "5.6.4.0-beta1"})
        result, rows = self.run_check()
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertNotIn("No finding.", result.stdout)
        self.assertRegex(result.stdout, r"\nIncomplete check: \d+ row\(s\) with a source error\.\n")
        for element, version in [("`laravel/mcp` (Packagist)", "1.5.0"), ("`lcobucci/jwt` (ZIP v9.9.9)", "5.6.4")]:
            with self.subTest(element=element):
                verdict = rows[element][3]
                self.assertIn(f"error: version '{version}' does not match version_normalized '{version}.0-beta1'",
                              verdict)
                self.assertNotIn("up to date", verdict)

    def test_a_repository_advisory_with_a_composer_name_without_its_vendor_and_project_is_an_incomplete_check(self):
        first = JWT_ADVISORIES[0]
        targets = [{**item, "package": {**item["package"], "name": "lcobucci/"}} for item in first["vulnerabilities"]]
        self.use_release([package("lcobucci/jwt", "5.6.2", JWT_SOURCE)])
        self.registry.repository_advisories["lcobucci/jwt"] = [{**first, "vulnerabilities": targets}]
        result, rows = self.run_check()
        self.assertIncomplete(result)
        self.assertEqual(rows["`lcobucci/jwt` (ZIP v9.9.9)"][2:], (
            "—", "new version under 7 days; latest installable: 5.6.3; "
                 "error: advisories of lcobucci/jwt: GHSA-fj46-qx9r-97pg: invalid package name 'lcobucci/'"))

    def test_a_docker_hub_page_whose_next_is_not_null_or_a_docker_hub_url_is_an_incomplete_check(self):
        tags = list(self.registry.docker)
        for value in ("", " ", "/docker/page2"):
            for extra, expected in [([], ("8.4.13", "8.4.13", "not checked", f"error: invalid next {value!r}")),
                                    # The tags of the page stay.
                                    ([("8.4.14", 10)], ("8.4.13", "8.4.14", "not checked",
                                                        f"outdated; error: invalid next {value!r}"))]:
                with self.subTest(next=value, extra=extra):
                    self.registry.docker_page, self.registry.docker = {"next": value}, tags + extra
                    result, rows = self.run_check()
                    self.assertIncomplete(result)
                    self.assertEqual(rows["`library/mysql` (Docker Hub)"], expected)


class Logic(TestCase):
    def test_version_ranges_of_github_advisories(self):
        several = ">=3.4.0,<3.4.6; >=4.0.0, <4.0.4; >=4.1.0, <4.1.5"
        cases = [("5.6.2", "<= 5.6.2", True), ("5.6.3", "<= 5.6.2", False), ("5.7.0", ">= 5.7.0, < 5.7.1", True),
                 ("5.7.1", ">= 5.7.0, < 5.7.1", False), ("4.0.3", several, True), ("4.0.4", several, False),
                 ("3.3.9", several, False), ("v2.4.0", "= 2.4.0", True), ("1.0.0", "1.0.0", True),
                 ("1.0.1", "> 1.0.0 || < 0.1", True), ("1.0.0", "!= 1.0.0", False),
                 ("1.0.0", ">= 1.0.0-beta.1, < 1.1.0", True), ("0.9.0", ">= 1.0.0-beta.1, < 1.1.0", False),
                 ("1.0.0-beta.2", ">= 1.0.0-beta.1, < 1.1.0", True), ("1.1.0", ">= 1.0.0-beta.1, < 1.1.0", False)]
        for version, ranges, expected in cases:
            with self.subTest(version=version, ranges=ranges):
                self.assertIs(WATCH["affected"](version, ranges), expected)
        for ranges in ("~1.0", "^1.0", "", ">= 1.x"):
            with self.subTest(ranges=ranges), self.assertRaisesRegex(ValueError, "Unknown version range"):
                WATCH["affected"]("1.0.0", ranges)

    def test_a_new_version_fails_after_seven_days(self):
        release = WATCH["Release"]
        now = datetime.datetime(2027, 1, 1, tzinfo=UTC)
        old, recent = now - 40 * DAY, now - 3 * DAY
        cases = [
            ("1.33.1", [release("1.33.1", old), release("1.34.0", recent)], ("1.34.0", "new version under 7 days", False)),
            ("1.33.1", [release("1.33.1", old), release("1.34.0", now - 7 * DAY)], ("1.34.0", "outdated", True)),
            ("1.33.1", [release("1.33.1", old), release("1.33.2", now - 10 * DAY), release("1.34.0", now - DAY)],
             ("1.34.0", "outdated", True)),
            ("1.33.1", [release("1.33.1", old), release("1.33.0", old)], ("1.33.1", "up to date", False)),
            ("v2.4.0", [release("2.4.0", old)], ("v2.4.0", "up to date", False)),
        ]
        for current, releases, expected in cases:
            with self.subTest(current=current, releases=releases):
                self.assertEqual(WATCH["version_verdict"](current, releases, now), (expected, ()))
        # A proven delay shows with the missing date.
        releases = [release("8.4.13", None), release("8.4.13.1", now - 8 * DAY), release("8.4.14", None)]
        self.assertEqual(WATCH["version_verdict"]("8.4.13", releases, now),
                         (("8.4.14", "outdated", True), ("no release date for 8.4.14",)))

    def test_the_7_days_count_up_to_the_latest_installable_release(self):
        release = WATCH["Release"]
        now = datetime.datetime(2027, 1, 1, tzinfo=UTC)
        base = [release("1.4.0", now - 40 * DAY), release("2.0.0", now - 30 * DAY), release("3.0.0", None)]
        cases = [("1.4.0", [], ("3.0.0", "up to date", False), ()),
                 ("1.5.0", [release("1.5.0", now - 3 * DAY)], ("3.0.0", "new version under 7 days", False), ()),
                 ("1.5.0", [release("1.5.0", now - 7 * DAY)], ("3.0.0", "outdated", True), ()),
                 ("1.4.0", [release("1.5.0", now - 7 * DAY)], ("3.0.0", "up to date", False), ()),
                 # Only the latest installable release counts: 2.0.0 is older, but 2.1.0 is the installable one.
                 ("2.1.0", [release("2.1.0", now - DAY)], ("3.0.0", "new version under 7 days", False), ()),
                 ("2.1.0", [release("2.1.0", None)], ("3.0.0", None, False), ("no release date for 2.1.0",)),
                 ("2.1.0", [], ("3.0.0", None, False), ("the source does not list 2.1.0",))]
        for installable, extra, expected, errors in cases:
            with self.subTest(installable=installable, extra=extra):
                self.assertEqual(WATCH["version_verdict"]("1.4.0", base + extra, now, installable), (expected, errors))
        self.assertEqual(WATCH["version_verdict"]("1.4.0", base[:1] + base[2:], now),
                         (("3.0.0", None, False), ("no release date for 3.0.0",)))

    def test_a_verdict_without_a_reference_or_a_date_is_an_error(self):
        release = WATCH["Release"]
        now = datetime.datetime(2027, 1, 1, tzinfo=UTC)
        # Without the current version, the verdict keeps the latest release and a proven delay only.
        cases = [("v2.4.0", [], ("—", None, False)),
                 ("8.4.13", [release("8.4.12", now - 40 * DAY)], ("8.4.12", None, False)),
                 ("8.4.13", [release("8.4.14", now - DAY)], ("8.4.14", None, False)),
                 ("8.4.13", [release("8.4.14", now - 8 * DAY)], ("8.4.14", "outdated", True))]
        for current, releases, expected in cases:
            with self.subTest(current=current, releases=releases):
                self.assertEqual(WATCH["version_verdict"](current, releases, now),
                                 (expected, (f"the source does not list {current}",)))
        cases = [([release("8.4.13", None), release("8.4.13.1", None)], "8.4.13.1", "no release date for 8.4.13.1"),
                 ([release("8.4.13", None), release("8.4.13.1", now - DAY), release("8.4.14", None)], "8.4.14",
                  "no release date for 8.4.14"),
                 # The source error of a release replaces the missing date.
                 ([release("8.4.13", None), release("8.4.14", None, False, "invalid date 'x' for 8.4.14")], "8.4.14",
                  None)]
        for releases, latest, message in cases:
            with self.subTest(releases=releases):
                self.assertEqual(WATCH["version_verdict"]("8.4.13", releases, now),
                                 ((latest, None, False), (message,) if message else ()))

    def test_stable_releases_of_each_source(self):
        minified = {"minified": "composer/2.0", "packages": {"acme/x": [
            {"name": "acme/x", "version": "v2.0.0", "version_normalized": "2.0.0.0", "time": "2026-12-10T16:54:13+00:00",
             "extra": {"branch": "2.x"}},
            {"version": "2.1.0-RC1", "version_normalized": "2.1.0.0-RC1", "time": "2026-12-20T00:00:00+00:00"},
            {"version": "v1.9.0", "version_normalized": "1.9.0.0", "extra": "__unset"},
        ]}}
        packagist = WATCH["packagist_releases"](minified, "acme/x").value
        self.assertEqual([(r.version, r.date.isoformat()) for r in packagist],
                         [("v2.0.0", "2026-12-10T16:54:13+00:00"), ("v1.9.0", "2026-12-20T00:00:00+00:00")])
        self.assertEqual(WATCH["expand"](minified["packages"]["acme/x"])[2],
                         {"name": "acme/x", "version": "v1.9.0", "version_normalized": "1.9.0.0",
                          "time": "2026-12-20T00:00:00+00:00"})
        tags = [{"name": name, "last_updated": "2026-12-22T05:03:03.89154Z", "tag_last_pushed": "2026-12-22T05:03:03.89154Z"}
                for name in ["8.4.13", "8.4.13-oracle", "8.4", "8.0.44", "9.5.0", "latest", "8.4.14.rc", "18.4.1"]]
        tags.insert(1, {"name": "8.4.13.1", "last_updated": "2026-12-30T00:00:00Z", "tag_last_pushed": "2026-12-20T00:00:00Z"})
        tags.append({"name": "8.4.14", "last_updated": None, "tag_last_pushed": None})
        self.assertEqual([(r.version, r.date and r.date.isoformat()) for r in WATCH["docker_releases"](tags, "8.4.13").value],
                         [("8.4.13", "2026-12-22T05:03:03.891540+00:00"), ("8.4.13.1", "2026-12-20T00:00:00+00:00"),
                          ("8.4", "2026-12-22T05:03:03.891540+00:00"), ("8.4.14", None)])
        index = [{"version": "v27.0.0-alpha.0.6.0", "date": "2026-12-29", "lts": False, "security": False},
                 {"version": "v26.1.0", "date": "2026-12-20", "lts": "Lion", "security": True},
                 {"version": "v24.25.0", "date": "2026-12-21", "lts": "Krypton", "security": True},
                 {"version": "v24.99.0", "date": "2026-12-21", "lts": False, "security": False},
                 {"version": "v24.24.0", "date": "2026-12-07", "lts": "Krypton", "security": False}]
        self.assertEqual(WATCH["node_releases"](index, "24.24.0"), ((
            WATCH["Release"]("24.25.0", datetime.datetime(2026, 12, 21, tzinfo=UTC), True),
            WATCH["Release"]("24.24.0", datetime.datetime(2026, 12, 7, tzinfo=UTC), False)), ()))
        pypi = {"releases": {"1.34.0": [{"upload_time_iso_8601": "2026-12-29T20:03:13.139434Z", "yanked": False},
                                        {"upload_time_iso_8601": "2026-12-29T20:03:11.235155Z", "yanked": False}],
                             "1.35.0rc1": [{"upload_time_iso_8601": "2026-12-30T00:00:00Z", "yanked": False}],
                             "1.33.2": [{"upload_time_iso_8601": "2026-12-20T00:00:00Z", "yanked": True}],
                             "1.33.0": []}}
        self.assertEqual([(r.version, r.date.isoformat()) for r in WATCH["pypi_releases"](pypi).value],
                         [("1.34.0", "2026-12-29T20:03:11.235155+00:00")])
        releases = [{"tag_name": "2.12.0-RC1", "published_at": "2026-12-20T00:00:00Z", "draft": False, "prerelease": True},
                    {"tag_name": "2.11.5", "published_at": "2026-12-21T00:00:00Z", "draft": True, "prerelease": False},
                    {"tag_name": "2.11.4", "published_at": "2026-12-09T16:17:00Z", "draft": False, "prerelease": False}]
        self.assertEqual([r.version for r in WATCH["github_releases"](releases).value], ["2.11.4"])

    def test_each_source_keeps_the_entries_that_it_can_read(self):
        node = WATCH["node_releases"]([
            {"version": "v24.25.0", "date": "2026-12-21", "lts": "Krypton", "security": True},
            {"date": "2026-12-20", "lts": "Krypton", "security": False},
            {"version": "v24.24.0", "date": "7 December", "lts": "Krypton", "security": False}], "24.24.0")
        self.assertEqual(node, ((
            WATCH["Release"]("24.25.0", datetime.datetime(2026, 12, 21, tzinfo=UTC), True),
            WATCH["Release"]("24.24.0", None, False, "invalid date '7 December' for 24.24.0")),
            ("no valid version", "invalid date '7 December' for 24.24.0")))
        packagist = WATCH["packagist_releases"]({"packages": {"acme/x": [
            {"version": "2.0.0", "version_normalized": "2.0.0.0", "time": "2026-12-10T00:00:00+00:00"},
            {"version": "next", "version_normalized": "1.9.0.0"},
            {"version": "1.8.0", "version_normalized": "1.8.0.0"}]}}, "acme/x")
        self.assertEqual([(r.version, r.date and r.date.isoformat()) for r in packagist.value],
                         [("2.0.0", "2026-12-10T00:00:00+00:00"), ("1.8.0", None)])
        self.assertEqual(packagist.errors, ("invalid version 'next'",))
        pypi = WATCH["pypi_releases"]({"releases": {"1.34.0": [{"upload_time_iso_8601": None, "yanked": False}],
                                                    "1.33.1": [{"upload_time_iso_8601": "2026-12-20T00:00:00Z", "yanked": False}],
                                                    "1.33.0": "files"}})
        self.assertEqual([r.version for r in pypi.value], ["1.34.0", "1.33.1"])
        self.assertEqual(pypi.errors, ("invalid date None for 1.34.0", "expected a list, not str"))
        github = WATCH["github_releases"]([{"tag_name": "2.11.4", "published_at": "2026-12-09T16:17:00Z",
                                            "draft": False, "prerelease": False},
                                           {"published_at": "2026-12-10T00:00:00Z", "draft": False, "prerelease": False}])
        self.assertEqual(([r.version for r in github.value], github.errors), (["2.11.4"], ("no valid tag_name",)))
        tags = WATCH["docker_releases"]([{"name": "8.4.13", "last_updated": "2026-12-22T00:00:00Z", "tag_last_pushed": "x"},
                                         {"name": 8}], "8.4.13")
        self.assertEqual(tags.errors, ("invalid date 'x' for 8.4.13", "no valid name"))
        self.assertEqual(tags.value[0].date, datetime.datetime(2026, 12, 22, tzinfo=UTC))

    def test_composer_audit_keeps_the_advisories_that_it_can_read(self):
        audit = WATCH["audit_ids"]({"acme/x": [{"advisoryId": "PKSA-1", "sources": [{"remoteId": "GHSA-aaaa-bbbb-cccc"}]},
                                               {"sources": [{"name": "FriendsOfPHP"}]}]}, {"acme/y": None})
        self.assertEqual(audit["acme/x"], ({"GHSA-aaaa-bbbb-cccc"}, ("composer audit: an advisory of acme/x has no ID",)))
        self.assertEqual(audit["acme/y"], ({"abandoned"}, ()))

    def test_a_pin_list_that_cannot_be_read_or_is_empty_is_an_incomplete_check(self):
        cases = [("{}", "error: .github/pinned-versions.json: no valid pins"), ('{"pins": []}', "error: .github/pinned-versions.json lists no version")]
        for content, verdict in cases:
            with self.subTest(content=content), tempfile.TemporaryDirectory() as folder:
                write(folder, {".github/pinned-versions.json": content})
                rows = WATCH["pin_rows"](NOW, Path(folder))
                self.assertEqual(rows, [WATCH["Row"]("Pinned versions", "—", "—", "—", verdict, True, True)])

    def test_report_table(self):
        row = WATCH["Row"]
        rows = [row("`zizmor` (PyPI)", "1.33.1", "1.34.0", "none", "new version under 7 days", False),
                row("Module ZIP", "—", "—", "—", "error: a | b", True, True)]
        self.assertEqual(WATCH["render"](rows), (
            "## Dependency watch\n\n"
            "| Element | Version | Latest | Advisory | Verdict |\n"
            "| --- | --- | --- | --- | --- |\n"
            "| `zizmor` (PyPI) | 1.33.1 | 1.34.0 | none | new version under 7 days |\n"
            "| Module ZIP | — | — | — | error: a \\| b |\n"
            "\n1 finding(s).\nIncomplete check: 1 row(s) with a source error.\n"))
        self.assertTrue(WATCH["render"](rows[:1]).endswith("\nNo finding.\n"))


def load(path):
    return yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)


def step(job, prefix):
    return next(item for item in job["steps"] if item.get("uses", "").startswith(prefix))


class Workflow(TestCase):
    def setUp(self):
        self.workflow = load(WORKFLOW)
        self.jobs = self.workflow["jobs"]

    def test_runs_each_tuesday_before_the_watch_routine_and_on_demand_with_a_zip(self):
        events = self.workflow["on"]
        self.assertEqual(set(events), {"schedule", "workflow_dispatch"})
        self.assertEqual(events["schedule"], [{"cron": "41 5 * * 2"}])
        self.assertEqual(events["workflow_dispatch"]["inputs"]["zip"]["type"], "string")
        self.assertEqual(events["workflow_dispatch"]["inputs"]["zip"]["required"], "false")

    def test_reads_only_and_uses_no_new_secret(self):
        self.assertEqual(self.workflow["permissions"], {})
        self.assertEqual(list(self.jobs), ["packages", "zizmor"])
        for name, job in self.jobs.items():
            with self.subTest(job=name):
                self.assertEqual(job["permissions"], {"contents": "read"})
                self.assertEqual(step(job, "actions/checkout@")["with"], {"persist-credentials": "false"})
        self.assertNotRegex(WORKFLOW.read_text(encoding="utf-8"), r"secrets\.")

    def test_runs_the_check_with_composer_and_the_zip_input(self):
        job = self.jobs["packages"]
        self.assertRegex(step(job, "shivammathur/setup-php@")["with"]["tools"], r"^composer:\d+\.\d+\.\d+$")
        run = next(item for item in job["steps"] if "run" in item)
        self.assertEqual(run["run"], "python3 scripts/dependency-watch.py")
        self.assertEqual(run["env"], {"GH_TOKEN": "${{ github.token }}", "ZIP": "${{ inputs.zip }}"})

    def test_runs_zizmor_as_its_workflow_with_the_online_audits(self):
        audit = step(load(ROOT / ".github/workflows/zizmor.yml")["jobs"]["zizmor"], "zizmorcore/zizmor-action@")
        weekly = step(self.jobs["zizmor"], "zizmorcore/zizmor-action@")
        self.assertEqual(weekly["uses"], audit["uses"])
        self.assertEqual(weekly["with"], {**audit["with"], "online-audits": "true"})
        self.assertNotIn("token", weekly["with"])


if __name__ == "__main__":
    main()
