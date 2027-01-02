"""Read measurements for this SHA and the most recent completed scheduled run."""
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import time
from datetime import datetime
import zipfile
import zlib

sys.dont_write_bytecode = True
from badges import RESOLUTIONS, calculate

ROOT = Path(__file__).resolve().parents[1]
API = f'{os.environ["GITHUB_API_URL"]}/repos/{os.environ["GITHUB_REPOSITORY"]}/actions'
SHA = os.environ["GITHUB_SHA"]
ERRORS = (OSError, ValueError, TypeError, KeyError, zipfile.BadZipFile, zlib.error, RuntimeError, subprocess.SubprocessError)


# https://docs.github.com/en/rest/actions/artifacts
# curl drops the Authorization header on a redirect to another host.
def download(path):
    return subprocess.run(["curl", "--silent", "--fail", "--location", "--max-time", "15",
                           "--max-filesize", "4194304", "--header", "Authorization: Bearer " + os.environ["GH_TOKEN"],
                           f"{API}/{path}"], capture_output=True, check=True, timeout=20).stdout


def listing(path, key):
    separator = "&" if "?" in path else "?"
    page = 1
    while True:
        response = json.loads(download(f"{path}{separator}per_page=100&page={page}"))
        yield from response[key]
        if len(response[key]) < 100:
            return
        page += 1


def latest_artifacts(run, prefix):
    latest = {}
    for artifact in listing(f'runs/{run["id"]}/artifacts', "artifacts"):
        name = artifact["name"]
        if not name.startswith(prefix):
            continue
        key, _, suffix = name[len(prefix):].rpartition("-")
        if not key or not suffix.isdecimal():
            continue
        attempt = int(suffix)
        if not 1 <= attempt <= run["run_attempt"]:
            continue
        if prefix == "mutation-" and attempt != run["run_attempt"]:
            continue
        if key not in latest or attempt > latest[key][0]:
            latest[key] = (attempt, artifact)
    return latest


def measurements(run, prefix):
    items = {}
    for key, (_, artifact) in latest_artifacts(run, prefix).items():
        if artifact["expired"]:
            continue
        try:
            raw = download(f'artifacts/{artifact["id"]}/zip')
            with zipfile.ZipFile(io.BytesIO(raw)) as archive:
                if archive.getinfo("measurement.json").file_size > 16384:
                    continue
                value = json.loads(archive.read("measurement.json"))
                if isinstance(value, dict):
                    items[key] = value
        except ERRORS:
            print("Unreadable measurement", file=sys.stderr)
    return items


def reused(run, jobs, step):
    if run["conclusion"] != "success":
        return False
    if run["event"] == "workflow_dispatch":
        return bool(jobs) and all(job["conclusion"] == "skipped" for job in jobs)
    return (run["event"] == "push" and run["head_branch"] == "main" and len(jobs) == 3
            and all(job["conclusion"] == "success" and any(
                s["name"] == step and s["conclusion"] == "skipped" for s in job["steps"]) for job in jobs))


# https://docs.github.com/en/rest/actions/workflow-runs
def current(workflow, prefix, job_prefix, step):
    try:
        for run in listing(f"workflows/{workflow}.yml/runs?head_sha={SHA}", "workflow_runs"):
            if run["head_sha"] != SHA or run["status"] != "completed":
                continue
            if run["conclusion"] not in ("success", "failure"):
                return {}
            jobs = [job for job in listing(f'runs/{run["id"]}/jobs', "jobs") if job["name"].startswith(job_prefix)]
            if reused(run, jobs, step):
                continue
            if len(jobs) != 3 or any(job["conclusion"] not in ("success", "failure") for job in jobs):
                return {}
            if workflow == "conformance" and any(job["conclusion"] != "success" for job in jobs):
                return {}
            return measurements(run, prefix)
    except ERRORS:
        print(f"Cannot read {workflow} checks", file=sys.stderr)
    return {}


def nightly():
    path = "workflows/composer.yml/runs?branch=main&event=schedule&status=completed"
    try:
        run = next(listing(path, "workflow_runs"), None)
        if run and run["conclusion"] == "success" and run["event"] == "schedule" and run["head_branch"] == "main":
            age = time.time() - datetime.fromisoformat(run["updated_at"]).timestamp()
            results = {resolution: {} for resolution in RESOLUTIONS}
            for key, value in measurements(run, "mutation-").items():
                resolution, _, batch = key.partition("-")
                results[resolution][batch] = value.get("counts")
            return age, results
    except ERRORS:
        print("Cannot read the nightly checks", file=sys.stderr)
    return None, {}


def collect():
    profiles = json.loads((ROOT / "tests/Conformance/profiles.json").read_text())
    checks = current("composer", "check-", "Composer harness (", "Install dependencies and run the harness in a disposable copy")
    verdicts = current("conformance", "profile-", "MCP conformance (", "MCP conformance of the installed module")
    age, mutation = nightly()
    return calculate({
        "inventory": json.loads((ROOT / "tests/Fixtures/bookstack-api.json").read_text()),
        "routes": (ROOT / "docs/routes.md").read_text(),
        "phpstan": (ROOT / "phpstan.neon").read_text(),
        "profiles": list(profiles),
        "conformance": {key: value.get("passed") for key, value in verdicts.items()},
        "checks": checks,
        "age": age,
        "mutation": mutation,
        "batches": json.loads((ROOT / "tests/Mutation/batches.json").read_text())["batches"],
        "files": [str(path.relative_to(ROOT)) for path in (ROOT / "src").rglob("*") if path.is_file()],
    })


if __name__ == "__main__":
    Path("badges.json").write_text(json.dumps(collect()))
