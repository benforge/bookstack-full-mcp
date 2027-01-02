"""Checks that the release ZIP holds only the tracked files of the Git SHA that it names.

A fictitious marker file, ignored through .git/info/exclude, is put in two
folders that the build copies into the ZIP. Git shows a clean working tree.
The build must keep the marker out of the ZIP, and the files of src/, module/
and LICENSE in the ZIP must be the files of the commit, byte for byte.
The ZIP must have the name bookstack-full-mcp-<version>.zip, and SHA256SUMS
and release.json must give this name and the SHA-256 of the ZIP.

The check runs in a new clone on a branch, then in a detached worktree of this
clone. The repository of this check stays as it is.

The builds of one SHA must give the same ZIP. The builds run at different
times, with different umasks and time zones. A third build writes its output
folder in the clone, so a Git checkout holds the Composer project of the build.

Git reads GIT_CEILING_DIRECTORIES as a list separated by ":". The build must
refuse an output folder whose path holds ":", before it writes any file.

Environment:
  HTTP_TEST_BOOKSTACK  BookStack v26.12.1 with its production dependencies.
  HTTP_TEST_WORK       Parent of the disposable folder (default TMPDIR, else /tmp).

Usage: python3 -I tests/Integration/release-provenance.py
"""

from pathlib import Path
import hashlib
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
BUILT = ("vendor/",)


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
    for filename in ("composer.json", "composer.lock"):
        files[filename] = (checkout / "release" / filename).read_bytes()
    return files


def check_release_files(name: str, checkout: Path, output: Path, release: dict) -> list[str]:
    """The ZIP is bookstack-full-mcp-<version>.zip, and SHA256SUMS and release.json give its name and SHA-256."""
    module = json.loads((checkout / "module/bookstack-module.json").read_text(encoding="utf-8"))
    zip_name = f"bookstack-full-mcp-{module['version']}.zip"
    files = sorted(path.name for path in output.iterdir())
    if files != sorted(["SHA256SUMS", "release.json", zip_name]):
        return [f"{name}: the output folder holds {files}, expected {zip_name}, SHA256SUMS and release.json."]

    errors = []
    sha256 = hashlib.sha256((output / zip_name).read_bytes()).hexdigest()
    if (release["zip"], release["zip_sha256"]) != (zip_name, sha256):
        errors.append(f"{name}: release.json names {release['zip']} with SHA-256 {release['zip_sha256']}, "
                      f"expected {zip_name} with SHA-256 {sha256}.")
    sums = (output / "SHA256SUMS").read_text(encoding="utf-8")
    if sums != f"{sha256}  {zip_name}\n":
        errors.append(f"{name}: SHA256SUMS is {sums!r}, expected the SHA-256 and the name of {zip_name}.")
    return errors


def check_build(name: str, checkout: Path, host: str, output: Path, conditions: dict) -> tuple[list[str], str]:
    """Builds the release of the checkout and checks it. Gives the errors and the SHA-256 of the ZIP."""
    errors = []
    sha = git("rev-parse", "HEAD", cwd=checkout).strip()

    for marker in MARKERS:
        (checkout / marker).write_text(MARKER_TEXT, encoding="utf-8")
        git("check-ignore", "--quiet", marker, cwd=checkout)
    if git("status", "--porcelain", cwd=checkout) != "":
        return [f"{name}: expected a clean working tree with the ignored markers."], ""

    build = subprocess.run(
        ["php", "scripts/build-release.php", host, str(output)],
        cwd=checkout, capture_output=True, text=True,
        env={**os.environ, "TZ": conditions["tz"]}, umask=conditions["umask"],
    )
    if build.returncode != 0:
        return [f"{name}: the build exited with {build.returncode}: {build.stderr.strip()[-500:]}"], ""

    release = json.loads((output / "release.json").read_text(encoding="utf-8"))
    if release["git_sha"] != sha:
        errors.append(f"{name}: release.json names {release['git_sha']}, the checkout is at {sha}.")

    found = check_release_files(name, checkout, output, release)
    if found:
        return errors + found, ""

    with zipfile.ZipFile(output / release["zip"]) as archive:
        entries = {
            info.filename.removeprefix("bookstack-full-mcp/"): archive.read(info)
            for info in archive.infolist() if not info.is_dir()
        }

    for marker in MARKERS:
        target = marker.removeprefix("module/")
        if target in entries:
            errors.append(f"{name}: the ZIP of {sha} holds the ignored marker {marker}.")

    def versions(data):
        return sorted((p["name"], p["version"]) for p in json.loads(data)["packages"])

    if versions(entries["vendor/composer/installed.json"]) != versions(entries["composer.lock"]):
        errors.append(f"{name}: the installed packages differ from the lock.")

    sources = {path: data for path, data in entries.items() if not path.startswith(BUILT)}
    if not (checkout / "release/composer.lock").is_file():
        return [f"{name}: missing release/composer.lock in {sha}."], ""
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
    return errors, release["zip_sha256"]


def check_refusal(name: str, checkout: Path, host: str, output: Path) -> list[str]:
    """The build refuses an output folder whose path holds the path separator, and writes nothing."""
    build = subprocess.run(
        ["php", "scripts/build-release.php", host, str(output)], cwd=checkout, capture_output=True, text=True,
    )
    errors = []
    if build.returncode == 0:
        errors.append(f"{name}: the build of {output} exited with 0, expected a refusal.")
    if str(output) not in build.stderr or "GIT_CEILING_DIRECTORIES" not in build.stderr:
        errors.append(f"{name}: the build did not give the folder and the reason: {build.stderr.strip()[-500:]!r}")
    if output.exists():
        errors.append(f"{name}: the build wrote {sorted(path.name for path in output.iterdir())} in {output}.")
        shutil.rmtree(output)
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

        builds = (
            ("checkout", clone, work / "release-checkout", {"tz": "UTC", "umask": 0o022}),
            ("detached-worktree", worktree, work / "release-detached-worktree", {"tz": "America/New_York", "umask": 0o002}),
            ("output-in-checkout", clone, clone / "release-output", {"tz": "Europe/Paris", "umask": 0o022}),
        )
        # This case runs first: a later build writes its output folder in the clone.
        errors = check_refusal("separator-in-output", clone, host, clone / "release-2026-12-29T04:00:00")
        for error in errors:
            print(error)
        print(f"{'FAIL' if errors else 'PASS'} separator-in-output")
        hashes = {}
        for name, checkout, output, conditions in builds:
            found, hashes[name] = check_build(name, checkout, host, output, conditions)
            for error in found:
                print(error)
            print(f"{'FAIL' if found else 'PASS'} {name}")
            errors += found
        if len(set(hashes.values())) != 1:
            errors.append(f"The builds of {sha} gave different ZIPs: {hashes}.")
            print(errors[-1])
    finally:
        shutil.rmtree(work)

    if errors:
        print("Release provenance checks failed.", file=sys.stderr)
        return 1
    print("Release provenance checks passed.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
