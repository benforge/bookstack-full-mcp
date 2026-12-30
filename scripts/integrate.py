"""Check, test, merge or land a candidate. Resume the same command after exit 75."""

import argparse
import hashlib
import json
import os
import re
import signal
import ssl
import subprocess
import sys
import tempfile
import time
from dataclasses import dataclass
from http.client import HTTPException, IncompleteRead
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import quote, urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

TOKEN = os.environ.pop("GH_TOKEN", "")
AUDIT = "Security audit of the workflows and the Dependabot configuration"
WATCHED = [".github/workflows/", ".github/dependabot.yml"]
HELPER = ["-c", "credential.helper=", "-c", "credential.helper=!gh auth git-credential"]


class Stop(Exception):
    def __init__(self, message, code=2):
        super().__init__(message)
        self.code = code


def output(message, stream=sys.stdout):
    print(str(message).replace(TOKEN, "[redacted]") if TOKEN else message, file=stream)


class Parser(argparse.ArgumentParser):
    def error(self, message):
        raise Stop(message, 64)


def arguments():
    parser = Parser(description=__doc__, allow_abbrev=False)
    parser.add_argument("command", choices=["check", "ci", "merge", "land"])
    parser.add_argument("branch")
    parser.add_argument("sha", type=str.lower)
    parser.add_argument("--repo", metavar="OWNER/NAME")
    parser.add_argument("--replace", metavar="OLD", type=str.lower,
                        help="Allow check or ci to replace the exact remote SHA.")
    parser.add_argument("--timeout", type=int, default=420, metavar="S",
                        help="Limit the command to S seconds (positive integer, default 420).")
    args = parser.parse_args()
    if args.timeout <= 0:
        parser.error("Use a positive number of seconds for --timeout.")
    if args.replace is not None and args.command not in ("check", "ci"):
        parser.error("Invalid replacement option.")
    for value in (args.sha, args.replace):
        if value is not None and not re.fullmatch("[0-9a-f]{40}", value):
            raise Stop("A SHA must have 40 hexadecimal digits.")
    return args


def run(*command, env=None, allowed=(0,)):
    result = subprocess.run(command, env=env, text=True, errors="replace", capture_output=True)
    if result.returncode not in allowed:
        raise Stop((result.stderr or result.stdout).strip() or f"{command[0]} failed.")
    return result


def git(*args, **options):
    return run("git", *args, **options).stdout.strip()


def ancestor(old, new):
    return run("git", "merge-base", "--is-ancestor", old, new, allowed=(0, 1)).returncode == 0


def repo_name(origin):
    path = urlsplit(origin).path if "://" in origin else origin.split(":", 1)[-1]
    return "/".join(path.rstrip("/").removesuffix(".git").split("/")[-2:])


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        raise Stop("The API redirected the request.")


class Api:
    def __init__(self, repo):
        if not re.fullmatch(r"[\w.-]+/[\w.-]+", repo):
            raise Stop("Use --repo OWNER/NAME.", 64)
        base = os.environ.get("GITHUB_API_URL", "https://api.github.com")
        self.url = base.rstrip("/") + "/repos/" + repo
        self.opener = build_opener(NoRedirect)
        self.default = self.get("")[0]["default_branch"]

    def get(self, path):
        request = Request(self.url + path, headers={"Accept": "application/vnd.github+json"})
        if TOKEN:
            request.add_unredirected_header("Authorization", "Bearer " + TOKEN)
        try:
            with self.opener.open(request) as response:
                return json.load(response), 'rel="next"' in response.headers.get("Link", "")
        except HTTPError:
            # An HTTP status error is also a URLError.
            raise
        except (URLError, ConnectionError, TimeoutError, IncompleteRead) as error:
            if isinstance(getattr(error, "reason", None), ssl.SSLError):
                # Every TLS error exits with 2, a handshake that the server interrupts included.
                # The command stops at each decision, and a TLS error needs a look at its cause first.
                raise Stop(f"API TLS error: {error.reason}.") from error
            raise Stop(f"API connection failed: {error}. Repeat the command to resume.", 75) from error

    def items(self, path, key=None, **params):
        page = 1
        while True:
            query = urlencode(dict(params, per_page=100, page=page))
            data, more = self.get(f"{path}?{query}")
            yield from data[key] if key else data
            if not more:
                return
            page += 1


class Origin:
    def __init__(self):
        self.url = git("remote", "get-url", "origin")

    def execute(self, *args):
        if self.url.startswith("https://"):
            return git(*HELPER, *args, env=dict(os.environ, GH_TOKEN=TOKEN))
        return git(*args)

    def heads(self, *branches):
        refs = [f"refs/heads/{name}" for name in branches]
        lines = self.execute("ls-remote", "--heads", "origin", *refs)
        return {ref.removeprefix("refs/heads/"): sha
                for sha, ref in map(str.split, lines.splitlines()) if ref in refs}

    def ensure_commit(self, sha):
        if not re.fullmatch("[0-9a-f]{40}", sha):
            raise Stop("Invalid remote SHA.")
        if run("git", "cat-file", "-e", sha + "^{commit}", allowed=(0, 1, 128)).returncode:
            self.execute("fetch", "--no-tags", "--no-write-fetch-head", "--refmap=", "origin", sha)

    def push(self, branch, sha, lease=None):
        if git("remote", "get-url", "--push", "--all", "origin") != self.url:
            raise Stop("The push URL differs from origin.")
        ref = f"refs/heads/{branch}"
        options = [f"--force-with-lease={ref}:{lease}"] if lease else []
        self.execute("push", "--no-follow-tags", *options, "origin", f"{sha}:{ref}")


def check_commits(default, base, sha):
    # Simulate the fast-forward to check exactly base..sha, even in a linked worktree.
    payload = {"repository": {"default_branch": default}, "ref": f"refs/heads/{default}",
               "before": base, "after": sha}
    with tempfile.NamedTemporaryFile(mode="w") as event:
        json.dump(payload, event)
        event.flush()
        env = dict(os.environ, GITHUB_EVENT_NAME="push", GITHUB_EVENT_PATH=event.name)
        run(sys.executable, Path(__file__).with_name("check-commits.py"), env=env)


def merge_tree(sha, base):
    if ancestor(base, sha):
        return None
    result = run("git", "merge-tree", "--write-tree", "--name-only", sha, base, allowed=(0, 1))
    tree, _, conflicts = result.stdout.partition("\n")
    if result.returncode:
        raise Stop("merge needed, merge-tree conflicts\n" + conflicts.split("\n\n")[0])
    return tree


def merge(sha, base, tree):
    if not tree:
        return sha
    env = os.environ.copy()
    for role in ("AUTHOR", "COMMITTER"):
        env[f"GIT_{role}_NAME"] = "benforge"
        env[f"GIT_{role}_EMAIL"] = "101741234+benforge@users.noreply.github.com"
    merged = git("commit-tree", tree, "-p", sha, "-p", base,
                 "-m", "chore: merge the updated main branch", env=env)
    if git("show", "--format=", "--remerge-diff", merged):
        raise Stop("The merge has a nonempty remerge diff.")
    return merged


@dataclass(frozen=True)
class Candidate:
    base: str
    head: str | None
    tree: str | None
    audit: bool

    def report(self, default, sha, audit_job=False):
        state = f"merge needed, merge-tree clean `{self.tree}`" if self.tree else "ancestor, merge-tree unnecessary"
        audit = "runs" if self.audit or audit_job else "unchanged"
        return f"## Candidate `{sha}`\n\n- {default} `{self.base}` ({state})\n- zizmor {audit}"


def inspect(args, api, origin):
    branch, sha = args.branch, args.sha
    for name in (branch, api.default):
        git("check-ref-format", f"refs/heads/{name}")
    if branch == api.default and args.command in ("ci", "land"):
        raise Stop(f"Cannot use the default branch {branch} as a candidate.")
    if git("cat-file", "-t", sha) != "commit" or not ancestor(f"refs/heads/{branch}", sha):
        raise Stop(f"The SHA must contain the local head of {branch}.")
    heads = origin.heads(api.default, branch)
    base, head = heads[api.default], heads.get(branch)
    origin.ensure_commit(base)
    check_commits(api.default, base, sha)
    tree = merge_tree(sha, base)
    if args.command == "land" and tree:
        raise Stop("A merge is necessary before landing.")
    if head:
        origin.ensure_commit(head)
    if args.command != "merge" and head != sha:
        if args.replace and args.replace != head:
            raise Stop(f"The lease does not match {branch}.")
        if head and not ancestor(head, sha) and not args.replace:
            raise Stop(f"The SHA does not contain remote {branch} at {head}.")
    audit = bool(git("diff", "--name-only", head or base, sha, "--", *WATCHED))
    if head == sha and args.command in ("ci", "land"):
        audit = audit_marker(api, args).exists()
    return Candidate(base, head, tree, audit)


def required_checks(api):
    checks = set()
    for rule in api.items("/rules/branches/" + quote(api.default, safe="")):
        if rule["type"] == "required_status_checks":
            for check in rule["parameters"]["required_status_checks"]:
                checks.add((check["context"], check.get("integration_id")))
    if not checks:
        raise Stop(f"The rules for {api.default} specify no required checks.")
    return checks


def latest_jobs(api, sha, required):
    latest = {}
    for job in api.items(f"/commits/{sha}/check-runs", "check_runs", filter="all"):
        if job.get("head_sha", sha) != sha:
            continue
        name = job["name"]
        for key in ((name, None), (name, (job.get("app") or {}).get("id"))):
            if key in required and (key not in latest or job["id"] > latest[key]["id"]):
                latest[key] = job
    return latest


def job_line(job):
    url = job["html_url"]
    match = re.search(r"/actions/runs/(\d+)", url + " " + (job.get("details_url") or ""))
    run_id = match[1] if match else job.get("run_id")
    if not run_id:
        raise Stop(f"Missing workflow run ID for {job['name']} at {url}.")
    return (f"- [{job['name']}]({url}) {job['conclusion']} (run {run_id}), "
            f"{job['started_at']} to {job['completed_at']}")


def previous_audit(api, origin, sha):
    tree = git("rev-parse", sha + ":.github")
    for run_info in api.items("/actions/workflows/zizmor.yml/runs", "workflow_runs", status="success"):
        if run_info["conclusion"] != "success":
            continue
        commit = run_info["head_sha"]
        try:
            origin.ensure_commit(commit)
            previous = git("rev-parse", commit + ":.github")
        except Stop as error:
            if error.code == 75:
                raise
            continue
        if previous == tree:
            return (f"- [zizmor.yml]({run_info['html_url']}) success (run {run_info['id']}) "
                    f"on `{commit}`, .github tree `{tree}`")
    raise Stop(f"No successful zizmor.yml run for .github tree {tree}.")


def proof(api, origin, args, audit, wait):
    sha = args.sha
    warn = not re.fullmatch(r"DEV-[^/]*", args.branch)
    required = required_checks(api)
    if audit:
        required.add((AUDIT, None))
    while True:
        jobs = latest_jobs(api, sha, required | {(AUDIT, None)})
        # A separate checkout can see the audit job without the local push record.
        if (AUDIT, None) in jobs:
            required.add((AUDIT, None))
        pending = []
        failures = []
        for key in required:
            job = jobs.get(key)
            if not job or job.get("status") != "completed":
                pending.append(key[0])
            elif job["conclusion"] != "success":
                failures.append(job_line(job))
        if failures:
            raise Stop("\n".join(failures), 1)
        if not pending:
            break
        if not wait:
            raise Stop("Pending checks: " + ", ".join(sorted(pending)))
        if warn and required.difference(jobs):
            output(f"A push to {args.branch} starts no checks. Use a DEV-* branch without a slash.", sys.stderr)
            warn = False
        time.sleep(5)
    lines = [job_line(job) for key, job in jobs.items() if key in required]
    has_audit = (AUDIT, None) in jobs
    if not has_audit:
        lines.append(previous_audit(api, origin, sha))
    return "\n".join(lines), has_audit


def land(origin, default, args, candidate):
    sha, branch = args.sha, args.branch
    if candidate.base != sha:
        origin.push(default, sha)
    heads = origin.heads(default, branch)
    if heads.get(default) != sha:
        raise Stop(f"Could not verify {default} at {sha}.")
    head = heads.get(branch)
    if head != candidate.head:
        raise Stop(f"Remote {branch} changed. Check its head before deletion.")
    report = f"- {default} `{candidate.base}` to `{sha}`"
    if not head:
        return report + f"\n- {branch} already absent"
    origin.push(branch, "", head)
    if origin.heads(branch):
        raise Stop(f"Remote {branch} still exists.")
    return report + f"\n- deleted {branch} at `{head}`"


def audit_marker(api, args):
    # Remember a triggered audit when the next call sees an already pushed SHA.
    key = hashlib.sha256(f"{api.url} {args.branch} {args.sha}".encode()).hexdigest()
    return Path(git("rev-parse", "--git-common-dir")) / "integration" / key


def timeout(*args):
    raise Stop("Integration timeout. Repeat the command to resume.", 75)


def main():
    args = arguments()
    signal.signal(signal.SIGALRM, timeout)
    signal.setitimer(signal.ITIMER_REAL, args.timeout)
    os.environ.update(GIT_TERMINAL_PROMPT="0", GIT_NO_REPLACE_OBJECTS="1")
    origin = Origin()
    api = Api(args.repo or repo_name(origin.url))
    candidate = inspect(args, api, origin)
    if args.command == "merge":
        return merge(args.sha, candidate.base, candidate.tree)
    if args.command == "check":
        return candidate.report(api.default, args.sha)

    wait = args.command == "ci"
    if wait and candidate.head != args.sha:
        marker = audit_marker(api, args)
        if candidate.audit:
            marker.parent.mkdir(exist_ok=True)
            marker.touch()
        else:
            marker.unlink(missing_ok=True)
        origin.push(args.branch, args.sha, args.replace)
    evidence, has_audit = proof(api, origin, args, candidate.audit, wait)
    if wait:
        if origin.heads(args.branch).get(args.branch) != args.sha:
            raise Stop(f"Remote {args.branch} changed during CI.")
    else:
        evidence += "\n" + land(origin, api.default, args, candidate)
    return candidate.report(api.default, args.sha, has_audit) + "\n" + evidence


if __name__ == "__main__":
    try:
        output(main())
    except Stop as error:
        output(error, sys.stderr)
        sys.exit(error.code)
    except (OSError, HTTPException, ValueError, KeyError, TypeError) as error:
        output(f"Cannot verify integration: {error}", sys.stderr)
        sys.exit(2)
