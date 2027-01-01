"""Report the known advisories and the outdated versions that Dependabot does not follow.

The check reads the packages of the module ZIP of the latest release, or of the ZIP at the URL
in ZIP. It looks for their advisories with composer audit, in the global advisory database of
GitHub and in the advisories of their source repository on GitHub.

.github/pinned-versions.json lists each version that the repository pins by hand:
its name, its official source, the file and line of each pin and the other names of its pins.

A version that is less than 7 days old does not fail the check. Each row that fails the check
counts as a finding, and the check exits with code 1. A source that fails, or that does not give
the data that the check needs, makes the check incomplete: its row keeps what the check read and fails.
Each entry of a source is read alone: an entry that the check cannot read adds its error to the row,
and the row keeps the other entries.
"""

import datetime
import http.client
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import urllib.error
import urllib.parse
import urllib.request
import zipfile
from pathlib import Path
from typing import NamedTuple

ROOT = Path(__file__).resolve().parents[1]
UTC = datetime.timezone.utc
COOLDOWN = datetime.timedelta(days=7)
AGENT = "bookstack-full-mcp-dependency-watch"
# The official source of each registry. The tests give local servers.
BASES = {"GITHUB_API_URL": "https://api.github.com", "PACKAGIST_URL": "https://repo.packagist.org",
         "DOCKER_HUB_URL": "https://hub.docker.com", "NODE_DIST_URL": "https://nodejs.org/dist",
         "PYPI_URL": "https://pypi.org"}
MODULE = "bookstack-full-mcp/"
MODULE_ZIP = re.compile(r"bookstack-full-mcp-.+\.zip")
# The GitHub repository in the source URL, the archive URL or the support.source URL of a package.
GITHUB_REPOSITORY = (re.compile(r"https://github\.com/([\w.-]+/[\w.-]+?)(?:\.git)?(?:/.*)?"),
                     re.compile(r"https://api\.github\.com/repos/([\w.-]+/[\w.-]+)/(?:zipball|tarball)/.*"))
# A version with an optional SemVer prerelease, for example 1.0.0-beta.1.
VERSION = re.compile(r"v?(\d+(?:\.\d+)*)(?:-([0-9A-Za-z.]+))?")
CONSTRAINT = re.compile(rf"(<=|>=|<|>|==|=|!=)?\s*({VERSION.pattern})")
# The errors of the data that a source gives. An error of this kind fails a row, never the whole report.
ERRORS = (OSError, ValueError, LookupError, TypeError, AttributeError, zipfile.BadZipFile, http.client.HTTPException)
PIN_LIST = ".github/pinned-versions.json"
SOURCES = {"packagist": "Packagist", "docker-hub": "Docker Hub", "node": "Node.js",
           "github-releases": "GitHub releases", "pypi": "PyPI"}
# The GitHub ecosystem of the advisories of each source, when the source has one.
ECOSYSTEMS = {"packagist": "composer", "pypi": "pip"}
# The tests of the CI checks hold example pins.
FIXTURES = ("tests/Integration/",)
NUMBER = r"v?\d+(?:\.\d+)+"
# A step of a workflow starts with "- ". Its action gives the name of its version input.
STEP = re.compile(r"^\s*-\s")
ACTION = re.compile(r"\buses:\s*['\"]?(?P<action>[\w.-]+/[\w./-]+?)@")
# Each form of pin: the file name it applies to (None for all files), a fast pattern that the
# line must contain, and the pattern of each pin on the line.
FORMS = [
    # An exact constraint. Dependabot keeps the constraints of composer.json (lockfile-only).
    ("composer.json", None, re.compile(rf'^\s*"(?P<name>[\w.-]+/[\w.-]+)":\s*"(?P<version>{NUMBER})"')),
    # A container image.
    (None, re.compile(r"\b(?:image|container):|docker://"),
     re.compile(rf"(?<![\w.-])(?P<name>[a-z0-9][\w./-]*):(?P<version>{NUMBER})\b")),
    # A setup action input. A series such as php-version: '8.5' gets the latest patch release.
    (None, re.compile("-version:"), re.compile(r"\b(?P<name>[a-z]+)-version:\s*['\"]?(?P<version>v?\d+\.\d+\.\d+)")),
    # A tool of setup-php.
    (None, re.compile(r"\btools:"), re.compile(rf"(?<![\w./-])(?P<name>[a-z][\w-]*):(?P<version>{NUMBER})\b")),
    # A pip requirement with an exact version and optional extras: NAME[EXTRA]==VERSION.
    (None, re.compile("=="),
     re.compile(r"(?<![\w.$=-])(?P<name>[A-Za-z0-9][\w.-]*)(?:\[[\w.,-]*\])?==(?P<version>\d(?:[\w.]*\w)?)")),
    # The version input of an action. The action of the step gives its name.
    (None, re.compile("version:"), re.compile(r"^\s*version:\s*['\"]?(?P<version>v?\d+\.\d+\.\d+)")),
]
# A pip install command, and the start of its here-document, for example <<'REQUIREMENTS'.
PIP_INSTALL = re.compile(r"\bpip3?\s+install\b")
HEREDOC = re.compile(r"<<-?\s*(['\"]?)(\w+)\1")
# In a pip command or in its here-document, a requirement can also have spaces, as pip allows:
# NAME [EXTRA] == VERSION. The arbitrary equality === gives an exact version too.
PIP_REQUIREMENT = re.compile(r"(?<![\w.$=-])(?P<name>[A-Za-z0-9][\w.-]*)\s*(?:\[[^\]]*\]\s*)?===?\s*"
                             r"(?P<version>\d(?:[\w.]*\w)?)")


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
    incomplete: bool = False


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


def requirements(line, heredoc):
    """Tell if the line holds pip requirements: a pip install command or a line of its here-document.

    heredoc is the end line of the open here-document, None if no here-document is open.
    Return the end line of the here-document that stays open, and the answer."""
    if heredoc:
        return (None, False) if line.strip() == heredoc else (heredoc, True)
    if PIP_INSTALL.search(line):
        match = HEREDOC.search(line)
        return match[2] if match else None, True
    return None, False


def scan(root):
    pins = []
    for path in files(root):
        try:
            text = (root / path).read_text(encoding="utf-8")
        except UnicodeDecodeError:
            continue
        forms = [(when, pattern) for name, when, pattern in FORMS if name in (None, Path(path).name)]
        action = heredoc = None
        for number, line in enumerate(text.splitlines(), 1):
            action = None if STEP.match(line) else action
            action = (ACTION.search(line) or {"action": action})["action"]
            heredoc, pip = requirements(line, heredoc)
            spans = set()
            for when, pattern in forms + ([(None, PIP_REQUIREMENT)] if pip else []):
                if when and not when.search(line):
                    continue
                for match in pattern.finditer(line):
                    if match.span() not in spans:
                        spans.add(match.span())
                        name = match.groupdict().get("name") or action or "version"
                        pins.append(Pin(path, number, name, match["version"]))
    return pins


def canonical(name):
    """Compare names as pip does: case and the runs of -, _ and . do not count."""
    return re.sub(r"[-_.]+", "-", name).lower()


def read_pins(root):
    """Return the listed pins with their version, and a failed row for each gap of the list."""
    found = {}
    for pin in scan(root):
        found.setdefault(f"{pin.path}:{pin.line}", []).append(pin)
    listed, pinned, findings = set(), [], []
    for entry in field(json.loads((root / PIN_LIST).read_text(encoding="utf-8")), "pins", list):
        name, source, locations = entry["name"], entry["source"], entry["locations"]
        if source not in SOURCES:
            raise ValueError(f"Unknown source {source} for {name}")
        listed.update(locations)
        names = {canonical(item) for item in [name, *entry.get("aliases", [])]}
        problems, versions = [], set()
        for location in locations:
            pins = found.get(location, [])
            if len(pins) != 1:
                problems.append(f"several pins on {location}" if pins else f"no pin at {location}")
            elif canonical(pins[0].name) not in names:
                problems.append(f"other name at {location}: {pins[0].name}")
            else:
                versions.add(pins[0].version)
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


class Release(NamedTuple):
    version: str
    date: datetime.datetime | None
    security: bool = False
    # The error of a date that the source gives in another format, or that it must give and does not.
    error: str | None = None


class Found(NamedTuple):
    """What a source gave: the value that the check read, and an error for each part that it could not read."""
    value: object
    errors: tuple = ()


class Verdict(NamedTuple):
    latest: str
    state: str | None
    late: bool


def field(item, key, kind=str):
    """Return a field of an entry of a source. A missing field, or a field of another type, is an error."""
    data = item.get(key) if isinstance(item, dict) else None
    if not isinstance(data, kind):
        raise ValueError(f"no valid {key}")
    return data


def as_list(items):
    if not isinstance(items, (list, tuple)):
        raise ValueError(f"expected a list, not {type(items).__name__}")
    return items


def version_key(version):
    """Order versions as SemVer: a prerelease such as 1.0.0-beta.1 comes before 1.0.0."""
    match = VERSION.fullmatch(version)
    if not match:
        raise ValueError(f"Unknown version {version}")
    parts = tuple(int(part) for part in match[1].split("."))
    labels = tuple((0, int(label), "") if label.isdigit() else (1, 0, label) for label in (match[2] or "").split(".") if label)
    return parts + (0,) * (8 - len(parts)) + ((0, labels) if labels else (1, ()))


def parse_date(text):
    """Read an ISO 8601 date. A date without a time zone is in UTC."""
    try:
        date = datetime.datetime.fromisoformat(text.replace("Z", "+00:00")) if isinstance(text, str) else None
    except ValueError:
        date = None
    if date is None:
        raise ValueError(f"invalid date {text!r}")
    return date if date.tzinfo else date.replace(tzinfo=UTC)


def release(version, dates, required=True, security=False):
    """Return a release and its date: the oldest of the dates that the source gives.

    A date in another format, or a missing date that the source must give, is the error of the release."""
    if not isinstance(version, str) or not VERSION.fullmatch(version):
        raise ValueError(f"invalid version {version!r}")
    read, errors = [], []
    for text in dates:
        if text is not None or required:
            try:
                read.append(parse_date(text))
            except ValueError as error:
                errors.append(f"{error} for {version}")
    return Release(version, min(read, default=None), security, "; ".join(dict.fromkeys(errors)) or None)


def releases_of(items, read):
    """Read each entry of a release list. Keep each release, and an error for each entry or date that fails."""
    kept, errors = [], []
    for item in as_list(items):
        try:
            result = read(item)
        except ERRORS as error:
            errors.append(str(error))
            continue
        if result:
            kept.append(result)
            errors += [result.error] if result.error else []
    return Found(tuple(kept), tuple(errors))


def affected(version, ranges):
    """Tell if the version is in the range of a GitHub advisory: ; or || between ranges, a comma in a range."""
    key = version_key(version)
    tests = {"<": key.__lt__, "<=": key.__le__, ">": key.__gt__, ">=": key.__ge__, "!=": key.__ne__}
    for group in re.split(r";|\|\|", ranges):
        holds = True
        for constraint in group.split(","):
            match = CONSTRAINT.fullmatch(constraint.strip())
            if not match:
                raise ValueError(f"Unknown version range: {ranges}")
            holds &= tests.get(match[1], key.__eq__)(version_key(match[2]))
        if holds:
            return True
    return False


def version_verdict(current, releases, now, installable=None):
    """Return the verdict of the current version, and an error for each date that it needs and does not have.

    The source must list the current version. Without an installable version, each newer release
    counts. With it, only the latest installable release counts: the 7 days start at its date.
    A release that counts and has no date gives an error, and a verdict only if another release
    proves the delay."""
    key = version_key(current)
    if not any(version_key(item.version) == key for item in releases):
        raise ValueError(f"the source does not list {current}")
    latest = max([current] + [item.version for item in releases], key=version_key)
    if installable is None:
        newer = [item for item in releases if version_key(item.version) > key]
    elif version_key(installable) <= key:
        newer = []
    else:
        newer = [item for item in releases if version_key(item.version) == version_key(installable)]
        if not newer:
            return Found(Verdict(latest, None, False), (f"the source does not list {installable}",))
    late = any(item.date and now - item.date >= COOLDOWN for item in newer)
    undated = [item for item in newer if item.date is None]
    # A release with a source error already gives its error.
    missing = sorted({item.version for item in undated if not item.error}, key=version_key)
    state = "outdated" if late else None if undated else "new version under 7 days" if newer else "up to date"
    return Found(Verdict(latest, state, late), ("no release date for " + ", ".join(missing),) if missing else ())


def expand(versions):
    """Expand the minified Composer 2 metadata, as MetadataMinifier::expand of composer/metadata-minifier."""
    expanded, current = [], None
    for data in versions:
        if current is None:
            current = dict(data)
        else:
            current = {**current, **data}
            current = {key: value for key, value in current.items() if value != "__unset"}
        expanded.append(current)
    return expanded


def packagist_releases(payload, name):
    """Keep the stable releases. Packagist can leave out the date of a release."""
    versions = field(field(payload, "packages", dict), name, list)
    if payload.get("minified") == "composer/2.0":
        versions = expand(versions)

    def read(data):
        if not re.fullmatch(r"\d+\.\d+\.\d+\.\d+", field(data, "version_normalized")):
            return None
        return release(data.get("version"), [data.get("time")], required=False)

    return releases_of(versions, read)


def docker_releases(tags, pinned):
    """Keep the tags of the series of the pinned tag, for example 8.4 for 8.4.13.

    Docker Hub gives the dates of the last update and of the last push of a tag, not the date of its
    first push. The tag exists since the older of the two dates at least. Docker Hub can leave them out."""
    series = re.escape(".".join(pinned.split(".")[:2]))

    def read(tag):
        name = field(tag, "name")
        if not re.fullmatch(rf"{series}(?:\.\d+)*", name):
            return None
        return release(name, [tag.get(key) for key in ("last_updated", "tag_last_pushed")], required=False)

    return releases_of(tags, read)


def node_releases(index, pinned):
    """Keep the LTS releases of the major version of the pinned release."""
    major = version_key(pinned)[0]

    def read(entry):
        version = field(entry, "version")
        if not field(entry, "lts", (str, bool)) or not re.fullmatch(r"v\d+\.\d+\.\d+", version) \
                or version_key(version)[0] != major:
            return None
        return release(version[1:], [entry.get("date")], security=field(entry, "security", bool))

    return releases_of(index, read)


def pypi_releases(payload):
    """Keep the final releases that have a file that is not yanked. The first upload gives the date."""

    def read(pair):
        version, items = pair
        if not re.fullmatch(r"\d+(?:\.\d+)*", version) or all([field(item, "yanked", bool) for item in as_list(items)]):
            return None
        return release(version, [item.get("upload_time_iso_8601") for item in items])

    return releases_of(list(field(payload, "releases", dict).items()), read)


def github_releases(items):
    def read(item):
        tag = field(item, "tag_name")
        if field(item, "draft", bool) or field(item, "prerelease", bool) or not re.fullmatch(r"v?\d+(?:\.\d+)*", tag):
            return None
        return release(tag.removeprefix("v"), [item.get("published_at")])

    return releases_of(items, read)


def base(name):
    return os.environ.get(name) or BASES[name]


def request(url):
    headers = {"User-Agent": AGENT}
    github = url.startswith(base("GITHUB_API_URL") + "/")
    if github:
        headers.update({"Accept": "application/vnd.github+json", "X-GitHub-Api-Version": "2022-11-28"})
    call = urllib.request.Request(url, headers=headers)
    token = os.environ.get("GH_TOKEN", "")
    if github and token:
        # A redirect to another host does not get the token.
        call.add_unredirected_header("Authorization", f"Bearer {token}")
    try:
        return urllib.request.urlopen(call, timeout=60)
    except urllib.error.HTTPError as error:
        raise OSError(f"HTTP {error.code} from {url}") from None


def get_json(url):
    with request(url) as response:
        return json.load(response)


def get_pages(url, results=None):
    """Read each page of a list: a GitHub list and its Link header, or the results of a Docker Hub page and its next URL.

    Return the items of the pages that it read, and the error of the page that fails. An error on the
    first page is the error of the call."""
    items, pages = [], 0
    try:
        while url:
            with request(url) as response:
                page = json.load(response)
                link = re.search(r'<([^>]+)>;\s*rel="next"', response.headers.get("Link", ""))
            items += as_list(page if results is None else field(page, results, list))
            url = (link[1] if link else None) if results is None else page.get("next")
            pages += 1
    except ERRORS as error:
        if not pages:
            raise
        return Found(tuple(items), (str(error),))
    return Found(tuple(items))


def global_advisories(ecosystem, name, version):
    query = urllib.parse.urlencode({"ecosystem": ecosystem, "affects": f"{name}@{version.removeprefix('v')}",
                                    "per_page": 100})
    items = get_pages(f"{base('GITHUB_API_URL')}/advisories?{query}")
    ids, errors = set(), list(items.errors)
    for item in items.value:
        try:
            ghsa = field(item, "ghsa_id")
        except ValueError as error:
            errors.append(f"global advisories: {error}")
        else:
            ids |= set() if item.get("withdrawn_at") else {ghsa}
    return Found(frozenset(ids), tuple(errors))


def source_repositories(package):
    """Return the GitHub repositories that the metadata of the package gives."""
    parts = [(package.get("source"), "url"), (package.get("dist"), "url"), (package.get("support"), "source")]
    urls = [part.get(key) for part, key in parts if isinstance(part, dict)]
    return {match[1] for url in urls if isinstance(url, str)
            for match in (pattern.fullmatch(url) for pattern in GITHUB_REPOSITORY) if match}


def applicable(advisory, package):
    """Return the ID of a repository advisory when it applies to the version of the package.

    An advisory that does not give each affected package and its version range cannot tell: it is an
    error, unless another of its ranges holds the version."""
    ghsa = field(advisory, "ghsa_id")
    if advisory.get("withdrawn_at"):
        return set()
    vulnerabilities = advisory.get("vulnerabilities")
    problems = [] if isinstance(vulnerabilities, list) and vulnerabilities else ["no affected package"]
    for vulnerability in vulnerabilities if isinstance(vulnerabilities, list) else []:
        target = vulnerability.get("package") if isinstance(vulnerability, dict) else None
        ranges = vulnerability.get("vulnerable_version_range") if isinstance(vulnerability, dict) else None
        if not isinstance(target, dict) or not isinstance(target.get("name"), str):
            problems.append("no affected package")
        elif (target.get("ecosystem"), target["name"].lower()) != ("composer", package["name"].lower()):
            continue
        elif not isinstance(ranges, str) or not ranges.strip():
            problems.append(f"no version range for {package['name']}")
        else:
            try:
                if affected(package["version"], ranges):
                    return {ghsa}
            except ValueError as error:
                problems.append(str(error))
    if problems:
        raise ValueError(f"{ghsa}: " + "; ".join(dict.fromkeys(problems)))
    return set()


def repository_advisories(package):
    """Read the published advisories of the GitHub repository of the package, as some are not in the global database.

    Each repository and each advisory is read alone: an error keeps the advisories that the check read."""
    repositories = source_repositories(package)
    if not repositories:
        raise ValueError(f"no GitHub repository for the advisories of {package['name']}")
    ids, errors = set(), []
    for repository in sorted(repositories):
        url = f"{base('GITHUB_API_URL')}/repos/{repository}/security-advisories?state=published&per_page=100"
        try:
            items = get_pages(url)
        except ERRORS as error:
            errors.append(str(error))
            continue
        errors += items.errors
        for item in items.value:
            try:
                ids |= applicable(item, package)
            except ERRORS as error:
                errors.append(f"advisories of {repository}: {error}")
    return Found(frozenset(ids), tuple(errors))


def packagist_versions(name):
    return packagist_releases(get_json(f"{base('PACKAGIST_URL')}/p2/{name}.json"), name)


def outcome(call, *arguments):
    """Return the result of the call, or its error for each row that needs the result."""
    try:
        return call(*arguments)
    except ERRORS as error:
        return error


def value(result):
    if isinstance(result, Exception):
        raise result
    return result


def security_releases(current, releases):
    """Return the newer Node.js releases that fix a vulnerability."""
    if releases is None:
        raise ValueError("no release list for the security releases")
    return {f"security release {item.version}" for item in releases
            if item.security and version_key(item.version) > version_key(current)}


def with_pages(pages, found):
    """Add the error of the pages to the releases that they gave."""
    return Found(found.value, pages.errors + found.errors)


def latest_versions(pin):
    """Return the releases of the source of the pin, and an error for each part that the check cannot read."""
    if pin.source == "packagist":
        return packagist_versions(pin.name)
    if pin.source == "docker-hub":
        namespace, repository = pin.name.split("/")
        series = ".".join(pin.version.split(".")[:2])
        tags = get_pages(f"{base('DOCKER_HUB_URL')}/v2/namespaces/{namespace}/repositories/{repository}/tags"
                         f"?page_size=100&name={series}", "results")
        return with_pages(tags, docker_releases(tags.value, pin.version))
    if pin.source == "node":
        return node_releases(get_json(f"{base('NODE_DIST_URL')}/index.json"), pin.version)
    if pin.source == "github-releases":
        items = get_pages(f"{base('GITHUB_API_URL')}/repos/{pin.name}/releases?per_page=100")
        return with_pages(items, github_releases(items.value))
    return pypi_releases(get_json(f"{base('PYPI_URL')}/pypi/{pin.name}/json"))


def checked(element, version, now, releases, advisories=None, installable=None):
    """Build the row of an element.

    releases returns its releases. advisories lists the calls that return its advisories from the
    releases, None if nothing checks them. installable returns the latest version that the PHP
    platform can install. A call returns its value, or a Found with its value and its errors. Each
    error goes to the row, and the row keeps what the calls read. Without the installable version
    that it needs, the row gives the latest release and no verdict."""
    errors = []

    def read(call):
        try:
            found = call()
        except ERRORS as error:
            found = Found(None, (str(error),))
        found = found if isinstance(found, Found) else Found(found)
        errors.extend(f"error: {item}" for item in found.errors)
        return found.value

    listed = read(releases)
    allowed = read(installable) if installable and listed is not None else None
    blind = installable is not None and allowed is None
    result = None if listed is None else read(lambda: version_verdict(version, listed, now, version if blind else allowed))
    latest, state, late = result or ("—", None, False)
    state, late = (None, False) if blind else (state, late)
    count = len(errors)
    found = None if advisories is None else set().union(*[read(lambda call=call: call(listed)) or ()
                                                          for call in advisories])
    unread = len(errors) > count
    advisory = "not checked" if found is None else ", ".join(sorted(found)) or ("—" if unread else "none")
    labels = {"abandoned" if item.startswith("abandoned") else "vulnerable" for item in found or ()}
    parts = sorted(labels, reverse=True) + ([state] if state else [])
    if result and allowed and version_key(allowed) != version_key(latest):
        parts.append(f"latest installable: {allowed}")
    verdict = "; ".join(parts + errors)
    return Row(element, version, latest, advisory, verdict, late or bool(found) or bool(errors), bool(errors))


def pin_row(pin, ceilings, now):
    advisories = [lambda _: global_advisories(pin.ecosystem, pin.name, pin.version)] if pin.ecosystem else None
    if pin.source == "node":
        advisories = [lambda listed: security_releases(pin.version, listed)]
    installable = (lambda: value(ceilings).get(pin.name, pin.version)) if pin.source == "packagist" else None
    return checked(f"`{pin.name}` ({SOURCES[pin.source]})", pin.version, now, lambda: latest_versions(pin),
                   advisories, installable)


def http_url(url):
    """Accept only an http or https URL for the ZIP: urllib also reads file URLs."""
    if not isinstance(url, str) or urllib.parse.urlsplit(url).scheme not in ("http", "https"):
        raise ValueError("Expected an http or https URL for the ZIP")
    return url


def zip_location():
    url = os.environ.get("ZIP", "")
    if url:
        return http_url(url), f"ZIP {Path(urllib.parse.urlsplit(url).path).name}"
    latest = get_json(f"{base('GITHUB_API_URL')}/repos/{os.environ['GITHUB_REPOSITORY']}/releases/latest")
    assets = [asset for asset in latest["assets"] if MODULE_ZIP.fullmatch(asset["name"])]
    if len(assets) != 1:
        raise ValueError(f"Expected one module ZIP in release {latest['tag_name']}")
    return http_url(assets[0]["browser_download_url"]), f"ZIP {latest['tag_name']}"


def extract(data, folder):
    """Write only the package files of the module folder. No other path of the ZIP reaches the disk."""
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        for name in ("composer.json", "composer.lock", "vendor/composer/installed.json"):
            if MODULE + name in archive.namelist():
                (folder / name).parent.mkdir(parents=True, exist_ok=True)
                (folder / name).write_bytes(archive.read(MODULE + name))


def zip_packages(folder):
    """Return the packages of the ZIP. Without composer.lock, write one from the installed packages for composer audit."""
    lock = folder / "composer.lock"
    if lock.is_file():
        return field(json.loads(lock.read_text(encoding="utf-8")), "packages", list)
    installed = folder / "vendor/composer/installed.json"
    if not installed.is_file():
        raise ValueError("The ZIP has neither composer.lock nor vendor/composer/installed.json")
    data = json.loads(installed.read_text(encoding="utf-8"))
    dev = as_list(data.get("dev-package-names", []))
    packages = [item for item in field(data, "packages", list) if not (isinstance(item, dict) and item.get("name") in dev)]
    lock.write_text(json.dumps({"packages": packages, "packages-dev": []}), encoding="utf-8")
    return packages


def advisory_id(advisory):
    """Return the GHSA ID of an advisory of composer audit, else its CVE, else its Packagist ID."""
    sources = advisory.get("sources")
    remote = [source.get("remoteId") for source in sources if isinstance(source, dict)] if isinstance(sources, list) else []
    ghsa = [item for item in remote if isinstance(item, str) and item.startswith("GHSA-")]
    found = ghsa[0] if ghsa else advisory.get("cve") or advisory.get("advisoryId")
    if not isinstance(found, str) or not found:
        raise ValueError("no ID")
    return found


def composer(folder, *arguments):
    """Run a Composer command with a JSON report. Return its result and its report, None if it is not JSON."""
    command = ["composer", *arguments, "--locked", "--no-dev", "--format=json", "--no-interaction"]
    result = subprocess.run(command, cwd=folder, capture_output=True, text=True, check=False)
    try:
        report = json.loads(result.stdout)
    except json.JSONDecodeError:
        report = None
    return result, report if isinstance(report, dict) else None


def failure(name, result):
    return ValueError(f"composer {name} failed with exit code {result.returncode}: {result.stderr.strip()}")


def composer_audit(folder):
    """Return the advisories and the abandoned packages that composer audit finds in the Packagist database."""
    if not (folder / "composer.json").is_file():
        raise ValueError("The ZIP has no composer.json")
    result, report = composer(folder, "audit")
    found = (report or {}).get("advisories") or {}
    abandoned = (report or {}).get("abandoned") or {}
    if report is None or "advisories" not in report or result.returncode not in (0, 1) \
            or (result.returncode and not found and not abandoned):
        raise failure("audit", result)
    return audit_ids(found, abandoned)


def audit_ids(found, abandoned):
    """Return the advisories of each package in the report of composer audit, and an error for each one without an ID."""
    ids, errors = {}, {}
    for name, advisories in found.items():
        ids[name], errors[name] = set(), []
        for advisory in advisories.values() if isinstance(advisories, dict) else advisories:
            try:
                ids[name].add(advisory_id(advisory))
            except ERRORS:
                errors[name].append(f"composer audit: an advisory of {name} has no ID")
    for name, replacement in abandoned.items():
        ids.setdefault(name, set()).add(f"abandoned, use {replacement}" if replacement else "abandoned")
    return {name: Found(frozenset(items), tuple(errors.get(name, ()))) for name, items in ids.items()}


def installable(folder):
    """Return the latest version that the platform of composer.json can install, for each outdated package."""
    result, report = composer(folder, "outdated")
    if result.returncode or report is None or not isinstance(report.get("locked"), list):
        raise failure("outdated", result)
    try:
        return {field(item, "name"): field(item, "latest") for item in report["locked"]}
    except ValueError as error:
        raise ValueError(f"composer outdated: {error}") from None


def module_php(root):
    """Return the lowest PHP version of the module, from a constraint such as ^8.3 in composer.json."""
    constraint = json.loads((root / "composer.json").read_text(encoding="utf-8"))["require"]["php"]
    match = re.fullmatch(r"\^(\d+\.\d+)", constraint)
    if not match:
        raise ValueError(f"Unsupported PHP constraint in composer.json: {constraint}")
    return f"{match[1]}.0"


def pin_ceilings(pinned, root):
    """Give Composer the Packagist pins with the lowest PHP version of the module."""
    packages = [{"name": pin.name, "version": pin.version, "type": "library"}
                for pin in pinned if pin.source == "packagist"]
    with tempfile.TemporaryDirectory() as folder:
        manifest = {"name": "benforge/dependency-watch", "config": {"platform": {"php": module_php(root)}}}
        Path(folder, "composer.json").write_text(json.dumps(manifest), encoding="utf-8")
        Path(folder, "composer.lock").write_text(json.dumps({"packages": packages, "packages-dev": []}), encoding="utf-8")
        return installable(Path(folder))


def zip_rows(now):
    try:
        url, label = zip_location()
        with tempfile.TemporaryDirectory() as folder, request(url) as response:
            extract(response.read(), Path(folder))
            packages = zip_packages(Path(folder))
            audit = outcome(composer_audit, Path(folder))
            ceilings = outcome(installable, Path(folder))
    except ERRORS as error:
        return [Row("Module ZIP", "—", "—", "—", f"error: {error}", True, True)]

    def row(item):
        try:
            name, version = field(item, "name"), field(item, "version")
        except ValueError as error:
            return Row(f"Package ({label})", "—", "—", "—", f"error: {error}", True, True)
        return checked(f"`{name}` ({label})", version, now, lambda: packagist_versions(name),
                       [lambda _: value(audit).get(name, set()), lambda _: repository_advisories(item),
                        lambda _: global_advisories("composer", name, version)],
                       lambda: value(ceilings).get(name, version))

    rows = [row(item) for item in packages]
    if rows:
        return rows
    # No row can give the errors of composer audit and composer outdated: the ZIP row gives them.
    errors = ["the ZIP lists no package"] + [str(item) for item in (audit, ceilings) if isinstance(item, Exception)]
    return [Row("Module ZIP", "—", "—", "—", "; ".join(f"error: {item}" for item in errors), True, True)]


def pin_rows(now, root=ROOT):
    try:
        pinned, findings = read_pins(root)
    except ERRORS as error:
        return [Row("Pinned versions", "—", "—", "—", f"error: {PIN_LIST}: {error}", True, True)]
    ceilings = outcome(pin_ceilings, pinned, root) if any(pin.source == "packagist" for pin in pinned) else {}
    rows = [pin_row(pin, ceilings, now) for pin in pinned] + findings
    return rows or [Row("Pinned versions", "—", "—", "—", f"error: {PIN_LIST} lists no version", True, True)]


def cell(text):
    """Keep a table cell on one line: a Composer error can have several lines."""
    return re.sub(r"\s*[\r\n]+\s*", " ", text).replace("|", "\\|")


def render(rows):
    lines = ["## Dependency watch", "", "| Element | Version | Latest | Advisory | Verdict |", "| --- | --- | --- | --- | --- |"]
    lines += ["| " + " | ".join(cell(item) for item in row[:5]) + " |" for row in rows]
    failed, incomplete = sum(row.fails for row in rows), sum(row.incomplete for row in rows)
    lines += ["", f"{failed} finding(s)." if failed else "No finding."]
    lines += [f"Incomplete check: {incomplete} row(s) with a source error."] if incomplete else []
    return "\n".join(lines) + "\n"


def main():
    now = datetime.datetime.now(UTC)
    rows = zip_rows(now) + pin_rows(now)
    report = render(rows)
    print(report, end="")
    summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if summary:
        with open(summary, "a", encoding="utf-8") as output:
            output.write(report)
    return 1 if any(row.fails for row in rows) else 0


if __name__ == "__main__":
    sys.exit(main())
