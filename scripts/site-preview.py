"""Publish the documentation site from a trusted local Git reference."""

import fcntl
import hashlib
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path


def git(*args):
    return subprocess.check_output(["git", "-C", os.environ["PREVIEW_REPO"], *args])


def inputs(commit):
    # Match linkedPages in site/.vitepress/config.mts, including links with fragments.
    pages = set()
    for name in git("ls-tree", "-z", "--name-only", f"{commit}:docs/guide").split(b"\0"):
        if name.endswith(b".md"):
            content = git("cat-file", "blob", f"{commit}:docs/guide/{os.fsdecode(name)}")
            pages.update(re.findall(rb"\]\(\.\./\.\./([\w.-]+\.md)[#)]", content))
    return ["site", "docs/guide", *sorted(pages)]


def build(commit, paths, work):
    with tempfile.TemporaryFile(dir=work) as archive:
        subprocess.run(["git", "-C", os.environ["PREVIEW_REPO"], "archive", commit, "--", *paths],
                       stdout=archive, check=True)
        archive.seek(0)
        subprocess.run(["tar", "-xf", "-"], cwd=work, stdin=archive, check=True)
    site = work / "site"
    subprocess.run(["npm", "ci", "--no-audit", "--no-fund"], cwd=site, check=True)
    subprocess.run(["npm", "run", "build"], cwd=site, check=True)
    dist = site / ".vitepress/dist"
    if not (dist / "index.html").is_file():
        raise RuntimeError("The site build did not produce index.html")
    return dist


def publish(target):
    ref = os.environ.get("PREVIEW_REF", "refs/remotes/origin/main")
    commit = git("rev-parse", "--verify", "--end-of-options", f"{ref}^{{commit}}").decode().strip()
    paths = inputs(commit)
    # Git tree IDs cover all files below site and docs/guide.
    digest = hashlib.sha256(git("ls-tree", "-z", commit, "--", *paths)).hexdigest()
    link = target / "www/bookstack-full-mcp"
    previous = link.resolve()
    releases = target / "releases"
    if previous.parent == releases and previous.name.startswith(digest + "-") and (link / "index.html").is_file():
        return

    print(f"Building {ref} at {commit}", flush=True)
    releases.mkdir(exist_ok=True)
    link.parent.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=target) as directory:
        work = Path(directory)
        dist = build(commit, paths, work)
        release = releases / f"{digest}-{work.name}"
        dist.rename(release)
        try:
            pending = work / "next"
            pending.symlink_to(release)
            pending.replace(link)
        except OSError:
            shutil.rmtree(release)
            raise

    for old in releases.iterdir():
        if old not in (previous, release) and re.fullmatch(r"[a-f0-9]{64}-tmp[\w-]+", old.name):
            shutil.rmtree(old)


def main():
    target = Path(os.environ["PREVIEW_TARGET"]).resolve(strict=True)
    lock = os.open(target, os.O_DIRECTORY)
    try:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        publish(target)
    finally:
        os.close(lock)


if __name__ == "__main__":
    try:
        main()
    except (KeyError, OSError, RuntimeError, subprocess.CalledProcessError) as error:
        sys.exit(f"Site preview failed: {error}")
