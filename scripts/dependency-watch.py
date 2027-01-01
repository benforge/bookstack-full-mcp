"""Report the known advisories and the outdated versions that Dependabot does not follow.

.github/pinned-versions.json lists each version that the repository pins by hand:
its name, its official source and the file and line of each pin.
"""

import json
import os
import re
from pathlib import Path
from typing import NamedTuple

ROOT = Path(__file__).resolve().parents[1]
PIN_LIST = ".github/pinned-versions.json"
SOURCES = {"packagist": "Packagist", "docker-hub": "Docker Hub", "node": "Node.js",
           "github-releases": "GitHub releases", "pypi": "PyPI"}
# The GitHub ecosystem of the advisories of each source, when the source has one.
ECOSYSTEMS = {"packagist": "composer", "pypi": "pip"}
# The tests of the CI checks hold example pins.
FIXTURES = ("tests/Integration/",)
NUMBER = r"v?\d+(?:\.\d+)+"
# Each form of pin: the file name it applies to (None for all files), a pattern that the line
# must contain, and the pattern of each pin on the line.
FORMS = [
    # An exact constraint. Dependabot keeps the constraints of composer.json (lockfile-only).
    ("composer.json", None, re.compile(rf'^\s*"(?P<name>[\w.-]+/[\w.-]+)":\s*"(?P<version>{NUMBER})"')),
    # A container image.
    (None, re.compile(r"\b(?:image|container):|docker://"),
     re.compile(rf"(?<![\w.-])(?P<name>[a-z0-9][\w./-]*):(?P<version>{NUMBER})\b")),
    # A setup action input. A series such as php-version: '8.5' gets the latest patch release.
    (None, None, re.compile(r"\b(?P<name>[a-z]+)-version:\s*['\"]?(?P<version>v?\d+\.\d+\.\d+)")),
    # A tool of setup-php.
    (None, re.compile(r"\btools:"), re.compile(rf"(?<![\w./-])(?P<name>[a-z][\w-]*):(?P<version>{NUMBER})\b")),
    # A pip requirement.
    (None, None, re.compile(r"^\s*(?P<name>[A-Za-z0-9][\w.-]*)==(?P<version>\d[\w.]*)")),
    # The version input of an action.
    (None, None, re.compile(r"^\s*(?P<name>version):\s*['\"]?(?P<version>v?\d+\.\d+\.\d+)")),
]


class Pin(NamedTuple):
    path: str
    line: int
    name: str
    version: str


class Pinned(NamedTuple):
    name: str
    source: str
    version: str
    locations: tuple
    ecosystem: str | None


class Row(NamedTuple):
    element: str
    version: str
    latest: str
    advisory: str
    verdict: str
    fails: bool


def ignored(root):
    """Return the anchored folders of .gitignore. The check runs in a Git archive too."""
    rules = [".git/"]
    path = root / ".gitignore"
    for line in path.read_text(encoding="utf-8").splitlines() if path.is_file() else []:
        if line.strip() and not line.startswith("#"):
            if not re.fullmatch(r"/[\w.-]+(?:/[\w.-]+)*/", line):
                raise ValueError(f"Unsupported .gitignore rule: {line}")
            rules.append(line[1:])
    return tuple(rules)


def files(root):
    skip = ignored(root) + FIXTURES
    for folder, folders, names in os.walk(root):
        base = Path(folder).relative_to(root).as_posix()
        prefix = "" if base == "." else f"{base}/"
        folders[:] = sorted(name for name in folders if not f"{prefix}{name}/".startswith(skip))
        for name in sorted(names):
            path = f"{prefix}{name}"
            if not path.startswith(skip):
                yield path


def scan(root):
    pins = []
    for path in files(root):
        try:
            text = (root / path).read_text(encoding="utf-8")
        except UnicodeDecodeError:
            continue
        for number, line in enumerate(text.splitlines(), 1):
            spans = set()
            for name, when, pattern in FORMS:
                if name not in (None, Path(path).name) or (when and not when.search(line)):
                    continue
                for match in pattern.finditer(line):
                    if match.span() not in spans:
                        spans.add(match.span())
                        pins.append(Pin(path, number, match["name"], match["version"]))
    return pins


def read_pins(root):
    """Return the listed pins with their version, and a failed row for each gap of the list."""
    found = {}
    for pin in scan(root):
        found.setdefault(f"{pin.path}:{pin.line}", []).append(pin)
    listed, pinned, findings = set(), [], []
    for entry in json.loads((root / PIN_LIST).read_text(encoding="utf-8"))["pins"]:
        name, source, locations = entry["name"], entry["source"], entry["locations"]
        if source not in SOURCES:
            raise ValueError(f"Unknown source {source} for {name}")
        listed.update(locations)
        problems, versions = [], set()
        for location in locations:
            pins = found.get(location, [])
            if len(pins) == 1:
                versions.add(pins[0].version)
            else:
                problems.append(f"several pins on {location}" if pins else f"no pin at {location}")
        if len(versions) > 1:
            problems.append("several versions: " + ", ".join(sorted(versions)))
        element = f"`{name}` ({SOURCES[source]})"
        findings += [Row(element, "—", "—", "—", problem, True) for problem in problems]
        if not problems:
            ecosystem = entry.get("ecosystem", ECOSYSTEMS.get(source))
            pinned.append(Pinned(name, source, versions.pop(), tuple(locations), ecosystem))
    for location, pins in found.items():
        if location not in listed:
            findings += [Row(f"`{pin.name}`", pin.version, "—", "—", f"not in {PIN_LIST}: {location}", True)
                         for pin in pins]
    return pinned, findings
