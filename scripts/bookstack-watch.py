"""Report differences from the pinned BookStack API."""

import json
import os
import re
import subprocess
import sys
from pathlib import Path


def compare(before, after):
    print(f"## BookStack {after['version']} compared with {before['version']}\n")
    changes = []
    for section in ("routes", "files"):
        old, new = before[section], after[section]
        for label, keys in (
            ("Added", new.keys() - old.keys()),
            ("Modified", {k for k in old.keys() & new.keys() if old[k] != new[k]}),
            ("Removed", old.keys() - new.keys()),
        ):
            changes.extend(f"- {label}: `{key}`" for key in sorted(keys))
    print("\n".join(changes) or "No changes.")
    return bool(changes)


BASELINE = Path(__file__).resolve().parents[1] / "tests/Fixtures/bookstack-api.json"
STABLE = re.compile(r"v[0-9]{2}\.(?:0[1-9]|1[0-2])(?:\.[0-9]+)?")


UPSTREAM = "https://github.com/BookStackApp/BookStack.git"


def check_tag(tag):
    if not STABLE.fullmatch(tag):
        raise SystemExit("Invalid stable tag. Use vYY.MM or vYY.MM.PATCH.")


def resolve():
    tag = os.environ.get("BOOKSTACK_TAG", "")
    if tag:
        check_tag(tag)
        ref = f"refs/tags/{tag}"
        # An annotated tag has a separate line for the commit it points to.
        lines = subprocess.check_output(
            ["git", "ls-remote", "--tags", UPSTREAM, ref, ref + "^{}"], text=True, timeout=60,
        )
        refs = {name: sha for sha, name in (line.split() for line in lines.splitlines())}
        if ref not in refs:
            raise SystemExit(f"Unknown BookStack tag {tag}")
        commit = refs.get(ref + "^{}", refs[ref])
    else:
        reference = json.loads(BASELINE.read_text())
        tag, commit = reference["version"], reference["commit"]
        check_tag(tag)
    if not re.fullmatch("[0-9a-f]{40}", commit):
        raise SystemExit("Invalid BookStack commit")
    with open(os.environ["GITHUB_OUTPUT"], "a") as output:
        print(f"version={tag}\ncommit={commit}", file=output)


def fetch(path):
    tag, commit = os.environ["BOOKSTACK_VERSION"], os.environ["BOOKSTACK_COMMIT"]
    subprocess.run(["git", "init", "-q", path], check=True)
    subprocess.run(["git", "-C", path, "fetch", "--depth", "1", UPSTREAM, commit], check=True, timeout=180)
    subprocess.run(["git", "-C", path, "checkout", "--detach", commit], check=True)
    actual = Path(path, "version").read_text().rstrip("\n")
    if actual != tag:
        raise SystemExit(f"Expected BookStack {tag}, got {actual}")
    print(f"bookstack/version = {tag} ({commit})")
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as summary:
        print(f"BookStack `{tag}` (`{commit}`)\n", file=summary)


def write_reference(target, tag, commit, inventory):
    if inventory["version"] != tag:
        raise SystemExit(f"Expected BookStack {tag}, got {inventory['version']}")
    reference = {"version": tag, "commit": commit, "routes": inventory["routes"], "files": inventory["files"]}
    target.write_text(json.dumps(reference, indent=4) + "\n")


def update(tag, path):
    check_tag(tag)
    git = ["git", "-C", path]
    commit = subprocess.check_output([*git, "rev-parse", "--verify", f"refs/tags/{tag}^{{commit}}"], text=True).strip()
    head = subprocess.check_output([*git, "rev-parse", "HEAD"], text=True).strip()
    if head != commit or subprocess.check_output([*git, "status", "--porcelain"]):
        raise SystemExit(f"Use a clean BookStack checkout at {tag}")
    script = Path(__file__).with_name("bookstack-inventory.php")
    inventory = json.loads(subprocess.check_output(["php", script, path]))
    write_reference(BASELINE, tag, commit, inventory)


def version(tag):
    return tuple(map(int, tag[1:].split(".")))


def newer_tags(tags, pinned):
    return sorted({tag for tag in tags if STABLE.fullmatch(tag) and version(tag) > version(pinned)}, key=version)


def list_tags():
    # https://forgejo.org/docs/latest/user/api/usage/#pagination
    # https://codeberg.org/api/swagger#/repository/repoListTags
    endpoint = "https://codeberg.org/api/v1/repos/bookstack/bookstack/tags"
    tags = set()
    page = 1
    while True:
        response = subprocess.check_output([
            "curl", "--fail", "--silent", "--show-error", "--max-time", "30",
            f"{endpoint}?limit=50&page={page}",
        ])
        batch = json.loads(response)
        if not isinstance(batch, list):
            raise ValueError("Invalid tag list")
        if not batch:
            return tags
        names = {item["name"] for item in batch}
        if names <= tags:
            raise ValueError("Repeated tag page")
        tags.update(names)
        page += 1


def discover():
    pinned = json.loads(BASELINE.read_text())["version"]
    tag = os.environ.get("TAG", "")
    if tag:
        if not STABLE.fullmatch(tag):
            raise SystemExit("Invalid stable tag")
        selected = [tag]
        message = f"Selected stable tag: {tag}"
    else:
        tags = list_tags()
        if pinned not in tags:
            raise ValueError(f"Missing pinned tag {pinned} on Codeberg")
        selected = newer_tags(tags, pinned)
        message = (f"Stable tags after {pinned}: {', '.join(selected)}" if selected
                   else f"No stable tag newer than {pinned}.")

    with open(os.environ["GITHUB_OUTPUT"], "a") as output:
        print(f"tags={json.dumps(selected)}", file=output)
    print(message)
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as summary:
        print(message, file=summary)


if __name__ == "__main__":
    match sys.argv[1:]:
        case ["resolve"]:
            resolve()
        case ["fetch", path]:
            fetch(path)
        case ["update", tag, path]:
            update(tag, path)
        case ["tags"]:
            discover()
        case ["compare", baseline, candidate]:
            sys.exit(compare(json.loads(Path(baseline).read_text()), json.loads(Path(candidate).read_text())))
        case _:
            raise SystemExit("Expected resolve, fetch PATH, update TAG PATH, tags or compare BASELINE CANDIDATE")
