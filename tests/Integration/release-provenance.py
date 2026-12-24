"""Checks that the release ZIP holds only the tracked files of the Git SHA that it names.

A fictitious marker file, ignored through .git/info/exclude, is put in two
folders that the build copies into the ZIP. Git shows a clean working tree.
The build must keep the marker out of the ZIP, and the files of src/, module/
and LICENSE in the ZIP must be the files of the commit, byte for byte.

The check runs in a new clone on a branch, then in a detached worktree of this
clone. The repository of this check stays as it is.

Environment:
  HTTP_TEST_BOOKSTACK  BookStack v26.12.1 with its production dependencies.
  HTTP_TEST_WORK       Parent of the disposable folder (default TMPDIR, else /tmp).

Usage: python3 -I tests/Integration/release-provenance.py
"""

from pathlib import Path
import json
import os
import shutil
import subprocess
import sys
import tempfile
import zipfile

REPOSITORY = Path(__file__).resolve().parents[2]
MARKERS = ("src/provenance-marker.txt", "module/templates/provenance-marker.txt")
MARKER_TEXT = "Fictitious ignored marker of the provenance check.\n"
# The build copies these entries of module/ to the top folder of the module.
MODULE_ENTRIES = ("bookstack-module.json", "functions.php", "templates/")
# The build makes these entries. They are not files of the repository.
BUILT = ("composer.json", "composer.lock", "vendor/")


def git(*arguments: str, cwd: Path = REPOSITORY) -> str:
    return subprocess.run(["git", "-C", str(cwd), *arguments], check=True, capture_output=True, text=True).stdout


def expected_files(checkout: Path, sha: str) -> dict[str, bytes]:
    """The tracked files that the ZIP must hold, by path in the module folder."""
    files = {}
    for path in git("ls-tree", "-r", "-z", "--name-only", sha, "--", "src", "module", "LICENSE", cwd=checkout).split("\0"):
        if not path:
            continue
        name = path.removeprefix("module/") if path.startswith("module/") else path
        if path.startswith("module/") and not name.startswith(MODULE_ENTRIES):
            continue
        files[name] = subprocess.run(
            ["git", "-C", str(checkout), "cat-file", "blob", f"{sha}:{path}"], check=True, capture_output=True,
        ).stdout
    return files


def check_build(name: str, checkout: Path, host: str, work: Path) -> list[str]:
    errors = []
    sha = git("rev-parse", "HEAD", cwd=checkout).strip()

    for marker in MARKERS:
        (checkout / marker).write_text(MARKER_TEXT, encoding="utf-8")
        git("check-ignore", "--quiet", marker, cwd=checkout)
    if git("status", "--porcelain", cwd=checkout) != "":
        return [f"{name}: expected a clean working tree with the ignored markers."]

    output = work / f"release-{name}"
    build = subprocess.run(
        ["php", "scripts/build-release.php", host, str(output)],
        cwd=checkout, capture_output=True, text=True,
    )
    if build.returncode != 0:
        return [f"{name}: the build exited with {build.returncode}: {build.stderr.strip()[-500:]}"]

    release = json.loads((output / "release.json").read_text(encoding="utf-8"))
    if release["git_sha"] != sha:
        errors.append(f"{name}: release.json names {release['git_sha']}, the checkout is at {sha}.")

    with zipfile.ZipFile(output / release["zip"]) as archive:
        entries = {
            info.filename.removeprefix("bookstack-full-mcp/"): archive.read(info)
            for info in archive.infolist() if not info.is_dir()
        }

    for marker in MARKERS:
        target = marker.removeprefix("module/")
        if target in entries:
            errors.append(f"{name}: the ZIP of {sha} holds the ignored marker {marker}.")

    sources = {path: data for path, data in entries.items() if not path.startswith(BUILT)}
    expected = expected_files(checkout, sha)
    for path in sorted(set(sources) - set(expected)):
        errors.append(f"{name}: the ZIP holds {path}, which is not a tracked file of {sha}.")
    for path in sorted(set(expected) - set(sources)):
        errors.append(f"{name}: the ZIP does not hold {path}, a tracked file of {sha}.")
    for path in sorted(set(expected) & set(sources)):
        if sources[path] != expected[path]:
            errors.append(f"{name}: {path} in the ZIP is not the file of {sha}.")

    if not errors:
        print(f"{name}: {release['zip']}, SHA-256 {release['zip_sha256']}, {len(expected)} source files match {sha}.")
    return errors


def main() -> int:
    host = os.environ.get("HTTP_TEST_BOOKSTACK", "")
    if not Path(host, "version").is_file():
        print("Set HTTP_TEST_BOOKSTACK to BookStack v26.12.1 with its production dependencies.", file=sys.stderr)
        return 2

    parent = os.environ.get("HTTP_TEST_WORK") or os.environ.get("TMPDIR") or "/tmp"
    work = Path(tempfile.mkdtemp(prefix="release-provenance.", dir=parent))
    try:
        sha = git("rev-parse", "HEAD").strip()
        clone = work / "clone"
        subprocess.run(["git", "clone", "--quiet", "--no-hardlinks", str(REPOSITORY), str(clone)], check=True)
        git("checkout", "--quiet", "-B", "provenance-check", sha, cwd=clone)
        with (clone / ".git/info/exclude").open("a", encoding="utf-8") as exclude:
            exclude.write("".join(f"/{marker}\n" for marker in MARKERS))

        worktree = work / "worktree"
        git("worktree", "add", "--quiet", "--detach", str(worktree), sha, cwd=clone)

        errors = []
        for name, checkout in (("checkout", clone), ("detached-worktree", worktree)):
            found = check_build(name, checkout, host, work)
            for error in found:
                print(error)
            print(f"{'FAIL' if found else 'PASS'} {name}")
            errors += found
    finally:
        shutil.rmtree(work)

    if errors:
        print("Release provenance checks failed.", file=sys.stderr)
        return 1
    print("Release provenance checks passed.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
