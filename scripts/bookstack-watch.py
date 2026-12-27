"""Report differences from the pinned BookStack API in a GitHub job summary."""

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
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as summary:
        print(message, file=summary)


if __name__ == "__main__":
    match sys.argv[1:]:
        case ["tags"]:
            discover()
        case ["compare", baseline, candidate]:
            sys.exit(compare(json.loads(Path(baseline).read_text()), json.loads(Path(candidate).read_text())))
        case _:
            raise SystemExit("Expected tags or compare BASELINE CANDIDATE")
