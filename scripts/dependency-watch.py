"""Report the known advisories and the outdated versions that Dependabot does not follow.

The check reads the packages of the module ZIP of the latest release, or of the ZIP at the URL
in ZIP. It looks for their advisories with composer audit, in the global advisory database of
GitHub and in the advisories of their source repository on GitHub.

.github/pinned-versions.json lists each version that the repository pins by hand:
its name, its official source, the file and line of each pin and the other names of its pins.

A version that is less than 7 days old does not fail the check. Each row that fails the check
counts as a finding, and the check exits with code 1. A source that fails, or that does not give
the data that the check needs, makes the check incomplete: its row keeps what the other sources gave
and fails.
"""

import datetime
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
ERRORS = (OSError, ValueError, KeyError, TypeError, zipfile.BadZipFile)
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
    # A pip requirement with an exact version, in a requirement list or in a pip install command.
    (None, re.compile("=="), re.compile(r"(?<![\w.$=-])(?P<name>[A-Za-z0-9][\w.-]*)==(?P<version>\d(?:[\w.]*\w)?)")),
    # The version input of an action. The action of the step gives its name.
    (None, re.compile("version:"), re.compile(r"^\s*version:\s*['\"]?(?P<version>v?\d+\.\d+\.\d+)")),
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


def scan(root):
    pins = []
    for path in files(root):
        try:
            text = (root / path).read_text(encoding="utf-8")
        except UnicodeDecodeError:
            continue
        forms = [(when, pattern) for name, when, pattern in FORMS if name in (None, Path(path).name)]
        action = None
        for number, line in enumerate(text.splitlines(), 1):
            action = None if STEP.match(line) else action
            action = (ACTION.search(line) or {"action": action})["action"]
            spans = set()
            for when, pattern in forms:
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
    for entry in json.loads((root / PIN_LIST).read_text(encoding="utf-8"))["pins"]:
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


def version_key(version):
    """Order versions as SemVer: a prerelease such as 1.0.0-beta.1 comes before 1.0.0."""
    match = VERSION.fullmatch(version)
    if not match:
        raise ValueError(f"Unknown version {version}")
    parts = tuple(int(part) for part in match[1].split("."))
    labels = tuple((0, int(label), "") if label.isdigit() else (1, 0, label) for label in (match[2] or "").split(".") if label)
    return parts + (0,) * (8 - len(parts)) + ((0, labels) if labels else (1, ()))


def parse_date(text):
    date = datetime.datetime.fromisoformat(text.replace("Z", "+00:00"))
    return date if date.tzinfo else date.replace(tzinfo=UTC)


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
    """Return the latest version, the verdict and whether it fails the check.

    The source must list the current version. The verdict counts only the newer releases up to the
    latest installable version, when it is known. A newer release without a date is an error,
    unless another newer release is 7 days old or more."""
    key = version_key(current)
    if not any(version_key(release.version) == key for release in releases):
        raise ValueError(f"the source does not list {current}")
    ceiling = version_key(installable) if installable else None
    newer = [release for release in releases if key < version_key(release.version)
             and (ceiling is None or version_key(release.version) <= ceiling)]
    latest = max([current] + [release.version for release in releases], key=version_key)
    if any(release.date and now - release.date >= COOLDOWN for release in newer):
        return latest, "outdated", True
    unknown = [release.version for release in newer if release.date is None]
    if unknown:
        raise ValueError("no release date for " + ", ".join(unknown))
    if newer:
        return latest, "new version under 7 days", False
    return latest, "up to date", False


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
    versions = payload["packages"][name]
    if payload.get("minified") == "composer/2.0":
        versions = expand(versions)
    return [Release(data["version"], parse_date(data["time"]) if data.get("time") else None)
            for data in versions if re.fullmatch(r"\d+\.\d+\.\d+\.\d+", data["version_normalized"])]


def docker_releases(tags, pinned):
    """Keep the tags of the series of the pinned tag, for example 8.4 for 8.4.13.

    Docker Hub gives the dates of the last update and of the last push of a tag, not the date of its
    first push. The tag exists since the older of the two dates at least."""
    series = re.escape(".".join(pinned.split(".")[:2]))
    return [Release(tag["name"], min((parse_date(tag[field]) for field in ("last_updated", "tag_last_pushed")
                                      if tag.get(field)), default=None))
            for tag in tags if re.fullmatch(rf"{series}(?:\.\d+)*", tag["name"])]


def node_releases(index, pinned):
    """Keep the LTS releases of the major version of the pinned release."""
    major = version_key(pinned)[0]
    return [Release(entry["version"][1:], parse_date(entry["date"]), bool(entry["security"]))
            for entry in index if entry["lts"] and re.fullmatch(r"v\d+\.\d+\.\d+", entry["version"])
            and version_key(entry["version"])[0] == major]


def pypi_releases(payload):
    """Keep the final releases that have a file that is not yanked. The first upload gives the date."""
    return [Release(version, min(parse_date(item["upload_time_iso_8601"]) for item in items))
            for version, items in payload["releases"].items()
            if re.fullmatch(r"\d+(?:\.\d+)*", version) and any(not item["yanked"] for item in items)]


def github_releases(items):
    return [Release(item["tag_name"].removeprefix("v"), parse_date(item["published_at"])) for item in items
            if not item["draft"] and not item["prerelease"] and re.fullmatch(r"v?\d+(?:\.\d+)*", item["tag_name"])]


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


def get_pages(url):
    """Read each page of a GitHub list. The Link header gives the next page."""
    items = []
    while url:
        with request(url) as response:
            items += json.load(response)
            link = re.search(r'<([^>]+)>;\s*rel="next"', response.headers.get("Link", ""))
        url = link[1] if link else None
    return items


def global_advisories(ecosystem, name, version):
    query = urllib.parse.urlencode({"ecosystem": ecosystem, "affects": f"{name}@{version.removeprefix('v')}",
                                    "per_page": 100})
    items = get_pages(f"{base('GITHUB_API_URL')}/advisories?{query}")
    return {item["ghsa_id"] for item in items if not item.get("withdrawn_at")}


def source_repositories(package):
    """Return the GitHub repositories that the metadata of the package gives."""
    urls = [(package.get("source") or {}).get("url"), (package.get("dist") or {}).get("url"),
            (package.get("support") or {}).get("source")]
    return {match[1] for url in urls if isinstance(url, str)
            for match in (pattern.fullmatch(url) for pattern in GITHUB_REPOSITORY) if match}


def repository_advisories(package):
    """Read the published advisories of the GitHub repository of the package, as some are not in the global database."""
    repositories = source_repositories(package)
    if not repositories:
        raise ValueError(f"no GitHub repository for the advisories of {package['name']}")
    ids = set()
    for repository in sorted(repositories):
        items = get_pages(f"{base('GITHUB_API_URL')}/repos/{repository}/security-advisories?state=published&per_page=100")
        ids |= {item["ghsa_id"] for item in items if not item.get("withdrawn_at")
                for vulnerability in item.get("vulnerabilities") or []
                if (vulnerability.get("package") or {}) == {"ecosystem": "composer", "name": package["name"]}
                and affected(package["version"], vulnerability.get("vulnerable_version_range") or "")}
    return ids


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
    return {f"security release {release.version}" for release in releases
            if release.security and version_key(release.version) > version_key(current)}


def latest_versions(pin):
    if pin.source == "packagist":
        return packagist_versions(pin.name)
    if pin.source == "docker-hub":
        namespace, repository = pin.name.split("/")
        series = ".".join(pin.version.split(".")[:2])
        url = f"{base('DOCKER_HUB_URL')}/v2/namespaces/{namespace}/repositories/{repository}/tags?page_size=100&name={series}"
        tags = []
        while url:
            page = get_json(url)
            tags += page["results"]
            url = page.get("next")
        return docker_releases(tags, pin.version)
    if pin.source == "node":
        return node_releases(get_json(f"{base('NODE_DIST_URL')}/index.json"), pin.version)
    if pin.source == "github-releases":
        return github_releases(get_pages(f"{base('GITHUB_API_URL')}/repos/{pin.name}/releases?per_page=100"))
    return pypi_releases(get_json(f"{base('PYPI_URL')}/pypi/{pin.name}/json"))


def checked(element, version, now, releases, advisories=None, installable=None):
    """Build the row of an element.

    releases returns its releases. advisories lists the calls that return its advisories from the
    releases, None if nothing checks them. installable returns the latest version that the PHP
    platform can install. A call that fails adds its error to the row, and the row keeps what the
    other calls read."""
    errors = []

    def attempt(call, default=None):
        try:
            return call()
        except ERRORS as error:
            errors.append(f"error: {error}")
            return default

    listed = attempt(releases)
    allowed = attempt(installable) if installable and listed is not None else None
    result = None if listed is None else attempt(lambda: version_verdict(version, listed, now, allowed))
    latest, state, late = result or ("—", None, False)
    read = len(errors)
    found = None if advisories is None else set().union(*[attempt(lambda: call(listed), set()) for call in advisories])
    unread = len(errors) > read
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


def zip_location():
    url = os.environ.get("ZIP", "")
    if url:
        if urllib.parse.urlsplit(url).scheme not in ("http", "https"):
            raise ValueError("Expected an http or https URL for the ZIP")
        return url, f"ZIP {Path(urllib.parse.urlsplit(url).path).name}"
    release = get_json(f"{base('GITHUB_API_URL')}/repos/{os.environ['GITHUB_REPOSITORY']}/releases/latest")
    assets = [asset for asset in release["assets"] if MODULE_ZIP.fullmatch(asset["name"])]
    if len(assets) != 1:
        raise ValueError(f"Expected one module ZIP in release {release['tag_name']}")
    return assets[0]["browser_download_url"], f"ZIP {release['tag_name']}"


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
        return json.loads(lock.read_text(encoding="utf-8"))["packages"]
    installed = folder / "vendor/composer/installed.json"
    if not installed.is_file():
        raise ValueError("The ZIP has neither composer.lock nor vendor/composer/installed.json")
    data = json.loads(installed.read_text(encoding="utf-8"))
    packages = [item for item in data["packages"] if item["name"] not in data.get("dev-package-names", [])]
    lock.write_text(json.dumps({"packages": packages, "packages-dev": []}), encoding="utf-8")
    return packages


def advisory_id(advisory):
    ghsa = [source["remoteId"] for source in advisory.get("sources", []) if source["remoteId"].startswith("GHSA-")]
    return ghsa[0] if ghsa else advisory.get("cve") or advisory["advisoryId"]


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
    ids = {}
    for name, advisories in found.items():
        items = advisories.values() if isinstance(advisories, dict) else advisories
        ids[name] = {advisory_id(advisory) for advisory in items}
    for name, replacement in abandoned.items():
        ids.setdefault(name, set()).add(f"abandoned, use {replacement}" if replacement else "abandoned")
    return ids


def installable(folder):
    """Return the latest version that the platform of composer.json can install, for each outdated package."""
    result, report = composer(folder, "outdated")
    if result.returncode or report is None or not isinstance(report.get("locked"), list):
        raise failure("outdated", result)
    return {item["name"]: item["latest"] for item in report["locked"]}


def module_php(root):
    """Return the lowest PHP version of the module, from a constraint such as ^8.3 in composer.json."""
    constraint = json.loads((root / "composer.json").read_text(encoding="utf-8"))["require"]["php"]
    match = re.fullmatch(r"\^(\d+\.\d+)", constraint)
    if not match:
        raise ValueError(f"Unsupported PHP constraint in composer.json: {constraint}")
    return f"{match[1]}.0"


def pin_ceilings(pinned):
    """Give Composer the Packagist pins with the lowest PHP version of the module."""
    packages = [{"name": pin.name, "version": pin.version, "type": "library"}
                for pin in pinned if pin.source == "packagist"]
    with tempfile.TemporaryDirectory() as folder:
        manifest = {"name": "benforge/dependency-watch", "config": {"platform": {"php": module_php(ROOT)}}}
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
        name, version = item["name"], item["version"]
        return checked(f"`{name}` ({label})", version, now, lambda: packagist_versions(name),
                       [lambda _: value(audit).get(name, set()), lambda _: repository_advisories(item),
                        lambda _: global_advisories("composer", name, version)],
                       lambda: value(ceilings).get(name, version))

    return [row(item) for item in packages]


def pin_rows(now):
    pinned, findings = read_pins(ROOT)
    ceilings = outcome(pin_ceilings, pinned)
    return [pin_row(pin, ceilings, now) for pin in pinned] + findings


def render(rows):
    lines = ["## Dependency watch", "", "| Element | Version | Latest | Advisory | Verdict |", "| --- | --- | --- | --- | --- |"]
    lines += ["| " + " | ".join(cell.replace("|", "\\|") for cell in row[:5]) + " |" for row in rows]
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
