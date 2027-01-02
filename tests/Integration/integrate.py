"""Exercise the integration commands with a local origin and a local API."""

import json
import os
import socket
import ssl
import subprocess
import sys
import tempfile
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import Event, Thread
from unittest import TestCase, main
from urllib.parse import urlsplit

SCRIPT = Path(__file__).resolve().parents[2] / "scripts/integrate.py"
TOKEN = "sample-token-for-output-tests"
NAME = "benforge"
EMAIL = "101741234+benforge@users.noreply.github.com"
AUDIT = "Security audit of the workflows and the Dependabot configuration"


def job(name="build", number=12, result="success"):
    return {
        "name": name, "id": number, "app": {"id": 8},
        "status": "completed" if result else "queued", "conclusion": result,
        "html_url": f"https://example.org/a/b/actions/runs/{number + 100}/job/{number}",
        "started_at": "2026-01-02T03:04:05Z",
        "completed_at": "2026-01-02T03:05:06Z" if result else None,
    }


class Api(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        path = urlsplit(self.path).path
        if self.headers.get("Authorization") != f"Bearer {TOKEN}":
            self.send_error(401)
            return
        if path not in self.server.routes:
            self.send_error(404)
            return
        data = self.server.routes[path]
        if callable(data):
            data = data()
        if data is None:
            # Close the connection before sending the HTTP status line.
            self.close_connection = True
            return
        self.send_response(200)
        if isinstance(data, bytes):
            # Promise more bytes than the body holds, then close the connection.
            self.send_header("Content-Length", str(len(data) + 50))
            self.close_connection = True
        self.end_headers()
        try:
            self.wfile.write(data if isinstance(data, bytes) else json.dumps(data).encode())
        except BrokenPipeError:
            pass


class Integration(TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.remote = self.root / "a/b.git"
        self.env = {k: v for k, v in os.environ.items() if not k.startswith("GIT_")}
        self.env.update(GIT_CONFIG_GLOBAL=os.devnull, GIT_CONFIG_NOSYSTEM="1")
        self.git("init", "-b", "trunk")
        self.git("init", "--bare", "-b", "trunk", str(self.remote))
        self.git("remote", "add", "origin", str(self.remote))
        self.git("config", "user.name", NAME)
        self.git("config", "user.email", EMAIL)
        self.base = self.commit(".github/workflows/test.yml")
        self.push(self.base, "trunk")
        self.git("switch", "-c", "topic")
        self.sha = self.commit("change")
        self.jobs = [job(), job("lint", 13)]
        self.runs = [{"id": 414, "conclusion": "success", "head_sha": self.base,
                      "html_url": "https://example.org/a/b/actions/runs/414"}]
        self.rules = [{"type": "required_status_checks", "parameters": {
            "required_status_checks": [{"context": "build", "integration_id": 8}, {"context": "lint"}]
        }}]
        server = ThreadingHTTPServer(("127.0.0.1", 0), Api)
        self.routes = server.routes = {
            "/repos/a/b": {"default_branch": "trunk"},
            "/repos/a/b/rules/branches/trunk": self.rules,
            "/repos/a/b/actions/workflows/zizmor.yml/runs": {"workflow_runs": self.runs},
        }
        self.env.update(GH_TOKEN=TOKEN, GITHUB_API_URL=f"http://127.0.0.1:{server.server_port}")
        thread = Thread(target=server.serve_forever, args=(0.01,))
        thread.start()
        self.addCleanup(server.server_close)
        self.addCleanup(thread.join)
        self.addCleanup(server.shutdown)

    def git(self, *args):
        return subprocess.check_output(["git", *args], cwd=self.root, env=self.env,
                                       stderr=subprocess.PIPE, text=True).strip()

    def commit(self, path, message="test: change a file", *args):
        file = self.root / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(message)
        self.git("add", path)
        self.git("commit", "-m", message, *args)
        return self.git("rev-parse", "HEAD")

    def push(self, sha, branch="topic"):
        self.git("push", "origin", f"{sha}:refs/heads/{branch}")

    def head(self, branch="topic"):
        return self.git("ls-remote", "origin", f"refs/heads/{branch}").partition("\t")[0]

    def advance(self, path="upstream", branch="trunk"):
        self.git("switch", "--detach", self.base)
        other = self.commit(path, "fix: update upstream")
        self.push(other, branch)
        self.git("switch", "topic")
        return other

    def hook(self, name, commands):
        file = self.remote / "hooks" / name
        file.write_text("#!/bin/sh\n" + commands + "\n")
        file.chmod(0o700)

    def move_topic_on_rules_request(self):
        def move():
            self.git("--git-dir", str(self.remote), "update-ref", "refs/heads/topic", self.base)
            return self.rules

        self.routes["/repos/a/b/rules/branches/trunk"] = move

    def invoke(self, command, *args, status=0, sha=None, branch="topic", repo=True, launcher=(str(SCRIPT),)):
        sha = sha or self.sha
        self.routes[f"/repos/a/b/commits/{sha}/check-runs"] = {"check_runs": self.jobs}
        options = ["--repo", "a/b"] if repo else []
        result = subprocess.run([sys.executable, *launcher, command, branch, sha, *options, *args],
                                cwd=self.root, env=self.env, text=True, capture_output=True, timeout=8)
        self.assertNotIn(TOKEN, result.stdout + result.stderr)
        self.assertTrue(SCRIPT.is_file(), "Missing integration command")
        self.assertEqual(status, result.returncode, result.stderr)
        return result.stdout if status == 0 else result.stderr

    def test_01_checks_full_sha_and_local_ancestry(self):
        for value in (self.sha[:12], "x" * 40):
            self.assertIn("40", self.invoke("check", sha=value, status=2))
        self.assertIn("topic", self.invoke("check", sha=self.base, status=2))
        self.assertEqual("", self.head())

    def test_02_reports_commit_errors(self):
        self.sha = self.commit("bad", "test: change\n\nCo-Authored-By: Other <a@example.org>",
                               "--author=Other <a@example.org>")
        error = self.invoke("ci", status=2)
        self.assertIn("unexpected author", error)
        self.assertIn("forbidden co-author key", error)
        self.assertEqual("", self.head())

    def test_03_reports_merge_state(self):
        self.advance()
        report = self.invoke("check")
        self.assertIn("merge needed", report)
        self.assertIn("merge-tree clean", report)
        self.git("switch", "trunk")
        self.git("merge", "--ff-only", "origin/trunk")
        self.push(self.commit("change", "fix: conflict"), "trunk")
        self.assertIn("change", self.invoke("check", status=2))

    def test_04_requires_exact_lease(self):
        old = self.advance(branch="topic")
        self.assertIn("topic", self.invoke("check", status=2))
        self.invoke("ci", "--replace", self.base, status=2)
        self.assertEqual(old, self.head())
        self.invoke("ci", "--replace", old)
        self.assertEqual(self.sha, self.head())

    def test_05_compares_watched_paths_with_previous_head(self):
        self.assertIn("zizmor unchanged", self.invoke("check", repo=False))
        self.sha = self.commit(".github/dependabot.yml")
        self.assertIn("zizmor runs", self.invoke("check"))
        self.push(self.sha)
        self.sha = self.commit("outside")
        self.assertIn("zizmor unchanged", self.invoke("check"))
        self.assertNotEqual(self.sha, self.head())

    def test_check_reports_an_audit_for_any_github_file(self):
        self.push(self.sha)
        self.sha = self.commit(".github/other")
        self.assertIn("zizmor runs", self.invoke("check"))

    def test_ci_waits_for_the_candidate_audit_for_any_github_file(self):
        self.push(self.sha)
        self.sha = self.commit(".github/other")
        self.assertIn("timeout", self.invoke("ci", "--timeout", "1", status=75))
        self.jobs.append(job(AUDIT, 14))
        report = self.invoke("ci")
        self.assertIn("zizmor runs", report)
        self.assertIn(self.jobs[-1]["html_url"], report)

    def test_06_pushes_only_candidate(self):
        self.assertIn("trunk", self.invoke("ci", branch="trunk", status=2))
        self.assertEqual(self.base, self.head("trunk"))
        self.invoke("ci")
        self.assertEqual(self.sha, self.head())

    def test_07_prints_checks_and_audit(self):
        self.sha = self.commit(".github/workflows/new.yml")
        self.jobs.append(job(AUDIT, 14))
        self.runs.clear()
        report = self.invoke("ci")
        for field in [self.sha, self.base, "ancestor", "merge-tree", "success", "112", "113", "114",
                      *[j["html_url"] for j in self.jobs], self.jobs[0]["started_at"], self.jobs[0]["completed_at"]]:
            self.assertIn(field, report)

    def test_08_reuses_only_a_success_with_the_same_tree(self):
        other = self.advance(".github/other", "other")
        run = self.runs.pop()
        self.runs.extend([dict(run, head_sha=other), dict(run, conclusion="failure")])
        self.assertIn("zizmor", self.invoke("ci", status=2))
        self.runs.append(run)
        report = self.invoke("ci")
        self.assertIn(run["html_url"], report)
        self.assertIn(self.git("rev-parse", "HEAD:.github"), report)

    def test_09_lists_all_failed_jobs(self):
        self.jobs[:] = [job(result="failure"), job("lint", 13, "cancelled")]
        error = self.invoke("ci", status=1)
        for field in ("failure", "cancelled", "112", "113", *[j["html_url"] for j in self.jobs]):
            self.assertIn(field, error)
        self.jobs[:] = [job(result="timed_out")]
        self.assertIn("timed_out", self.invoke("ci", status=1))

    def test_10_resumes_without_push_and_still_requires_audit(self):
        self.sha = self.commit(".github/workflows/new.yml")
        self.jobs[0] = job(result=None)
        start = time.monotonic()
        self.assertIn("timeout", self.invoke("ci", "--timeout", "1", status=75))
        self.assertLess(time.monotonic() - start, 3)
        self.assertEqual(self.sha, self.head())
        self.git("remote", "set-url", "--push", "origin", str(self.root / "missing"))
        self.jobs[0] = job()
        self.jobs.append(job(AUDIT, 14, "failure"))
        self.assertIn(AUDIT, self.invoke("ci", status=1))
        self.jobs[-1] = job(AUDIT, 15)
        self.assertIn("zizmor runs", self.invoke("ci"))

    def test_11_uses_latest_run_of_required_app(self):
        self.jobs.extend([job(number=10, result="failure"), dict(job(number=20, result="failure"), app={"id": 9})])
        self.assertIn(self.jobs[0]["html_url"], self.invoke("ci"))
        self.jobs.insert(0, job(number=19, result="failure"))
        self.assertIn("failure", self.invoke("ci", status=1))

    def test_12_merge_is_optional(self):
        self.assertIn(self.sha, self.invoke("merge"))
        self.assertEqual(self.sha, self.git("rev-parse", "HEAD"))

    def test_13_creates_only_a_clean_merge_object(self):
        base = self.advance()
        self.git("config", "user.name", "Other")
        (self.root / "change").write_text("local")
        merged = self.invoke("merge").strip()
        self.assertEqual(f"{self.sha} {base}", self.git("show", "-s", "--format=%P", merged))
        identity = f"{NAME} <{EMAIL}>"
        self.assertEqual([identity, identity, "chore: merge the updated main branch"],
                         self.git("show", "-s", "--format=%an <%ae>%n%cn <%ce>%n%B", merged).splitlines())
        self.assertEqual("", self.git("show", "--format=", "--remerge-diff", merged))
        self.assertEqual(self.sha, self.git("rev-parse", "topic"))
        self.assertEqual("local", (self.root / "change").read_text())
        self.assertEqual("", self.head())
        self.invoke("check", sha=merged)

    def test_14_refuses_conflicts(self):
        self.advance("change")
        self.assertIn("change", self.invoke("merge", status=2))
        self.assertNotIn("unreachable commit", self.git("fsck", "--no-reflogs", "--unreachable"))
        self.assertEqual(self.sha, self.git("rev-parse", "HEAD"))

    def test_15_refuses_stale_base(self):
        base = self.advance()
        self.push(self.sha)
        self.assertIn("merge", self.invoke("land", status=2))
        self.assertEqual(base, self.head("trunk"))
        self.assertEqual(self.sha, self.head())

    def test_16_does_not_wait_or_push_without_proof(self):
        self.push(self.sha)
        self.jobs[0] = job(result=None)
        self.assertIn("build", self.invoke("land", status=2))
        self.jobs[0] = job(result="failure")
        self.invoke("land", status=1)
        self.jobs[0] = job()
        self.runs.clear()
        self.invoke("land", status=2)
        self.assertEqual(self.base, self.head("trunk"))
        self.assertEqual(self.sha, self.head())

    def test_17_lands_and_deletes_only_remote_topic(self):
        self.push(self.sha)
        candidate = self.commit("extra")
        (self.root / "extra").write_text("local")
        report = self.invoke("land", sha=candidate)
        for value in (self.sha, candidate, self.base, "deleted"):
            self.assertIn(value, report)
        self.assertEqual(candidate, self.head("trunk"))
        self.assertEqual("", self.head())
        self.assertEqual(candidate, self.git("rev-parse", "topic"))
        self.assertEqual("local", (self.root / "extra").read_text())

    def test_18_preserves_unmerged_or_moved_head(self):
        other = self.advance(branch="topic")
        self.invoke("land", status=2)
        self.assertEqual(other, self.head())
        self.git("push", "--force", "origin", "topic")
        self.hook("post-receive", f"git update-ref refs/heads/topic {self.base}")
        self.invoke("land", status=2)
        self.assertEqual(self.base, self.head())

    def test_19_reports_remote_refusal(self):
        self.push(self.sha)
        self.hook("pre-receive", "echo 'rule denied' >&2\nexit 1")
        self.assertIn("rule denied", self.invoke("land", status=2))
        self.assertEqual(self.base, self.head("trunk"))
        self.assertEqual(self.sha, self.head())

    def test_20_skips_completed_default_push(self):
        self.push(self.sha)
        self.push(self.sha, "trunk")
        self.hook("pre-receive", 'read old new ref\ntest "$ref" = refs/heads/topic')
        self.assertIn("deleted", self.invoke("land"))
        self.assertEqual("", self.head())

    def test_21_redacts_remote_output_and_usage_errors(self):
        self.hook("pre-receive", f"echo 'denied {TOKEN}' >&2\nexit 1")
        self.assertIn("denied", self.invoke("ci", status=2))
        self.invoke("check", "--" + TOKEN, status=64)

    def test_22_limits_slow_api_requests(self):
        def delayed():
            time.sleep(4)
            return self.rules

        self.routes["/repos/a/b/rules/branches/trunk"] = delayed
        start = time.monotonic()
        self.invoke("ci", "--timeout", "1", status=75)
        self.assertLess(time.monotonic() - start, 3)

    def test_23_rechecks_head_after_ci_even_when_already_landed(self):
        self.push(self.sha)
        self.push(self.sha, "trunk")

        self.move_topic_on_rules_request()
        self.invoke("land", status=2)
        self.assertEqual(self.base, self.head())

    def test_24_limits_repository_lookup(self):
        def delayed():
            time.sleep(4)
            return {"default_branch": "trunk"}

        self.routes["/repos/a/b"] = delayed
        self.invoke("check", "--timeout", "1", status=75)

    def test_25_land_rejects_failed_audit_from_another_checkout(self):
        self.push(self.sha)
        self.jobs.append(job(AUDIT, 14, "failure"))
        self.assertIn(AUDIT, self.invoke("land", status=1))
        self.assertEqual(self.base, self.head("trunk"))
        self.assertEqual(self.sha, self.head())

    def test_26_leases_deletion_against_a_last_second_change(self):
        self.push(self.sha)
        self.push(self.sha, "trunk")
        # Move the branch after ls-remote, before receive-pack advertises its refs.
        self.git("config", "remote.origin.receivepack",
                 f"git --git-dir=a/b.git update-ref refs/heads/topic {self.base} && git receive-pack")
        self.invoke("land", status=2)
        self.assertEqual(self.base, self.head())

    def test_27_detects_a_branch_restored_after_deletion(self):
        self.push(self.sha)
        self.push(self.sha, "trunk")
        self.hook("post-receive", f"git update-ref refs/heads/topic {self.sha}")
        self.assertIn("still exists", self.invoke("land", status=2))
        self.assertEqual(self.sha, self.head())

    def test_28_rechecks_the_candidate_after_ci(self):
        self.move_topic_on_rules_request()
        self.assertIn("changed during CI", self.invoke("ci", status=2))
        self.assertEqual(self.base, self.head())

    def test_29_ignores_success_on_another_sha(self):
        self.jobs[0]["head_sha"] = self.base
        self.assertIn("build", self.invoke("land", status=2))
        self.assertEqual(self.base, self.head("trunk"))

    def test_30_requires_the_checks_from_branch_rules(self):
        self.rules[0]["parameters"]["required_status_checks"].append({"context": "package"})
        self.assertIn("package", self.invoke("land", status=2))
        self.assertEqual(self.base, self.head("trunk"))
        self.jobs.append(job("package", 14))
        self.assertIn(self.jobs[-1]["html_url"], self.invoke("land"))

    def test_31_rejects_a_forbidden_term_before_push(self):
        self.sha = self.commit("bad", "test: change for DEV-83")
        self.assertIn("DEV-83", self.invoke("ci", status=2))
        self.assertEqual("", self.head())

    def test_32_refuses_empty_rules_even_with_an_audit(self):
        self.rules.clear()
        self.sha = self.commit(".github/workflows/new.yml")
        self.jobs.append(job(AUDIT, 14))
        for command in ("ci", "land"):
            with self.subTest(command=command):
                self.assertIn("required checks", self.invoke(command, status=2))
                self.assertEqual(self.base, self.head("trunk"))

    def test_33_explains_missing_workflows_on_non_candidate_branches(self):
        self.jobs.clear()
        for branch in ("topic", "DEV-1/change", "DEV-2"):
            with self.subTest(branch=branch):
                if branch != "topic":
                    self.git("branch", branch)
                error = self.invoke("ci", "--timeout", "1", branch=branch, status=75)
                if branch == "DEV-2":
                    self.assertNotIn("DEV-*", error)
                else:
                    self.assertIn(branch, error)
                    self.assertIn("DEV-*", error)

    def test_34_rejects_zero_timeout_before_any_push(self):
        for command in ("check", "ci", "merge", "land"):
            with self.subTest(command=command):
                self.assertIn("timeout", self.invoke(command, "--timeout", "0", status=64))
        self.assertEqual("", self.head())

    def test_35_ci_rejects_a_failed_audit_despite_a_matching_tree(self):
        self.push(self.sha)
        self.jobs.append(job(AUDIT, 14, "failure"))
        self.assertIn(AUDIT, self.invoke("ci", status=1))

    def test_36_both_commands_use_the_current_audit_without_history(self):
        self.push(self.sha)
        self.jobs.append(job(AUDIT, 14))
        self.runs.clear()
        for command in ("ci", "land"):
            with self.subTest(command=command):
                report = self.invoke(command)
                self.assertIn(self.jobs[-1]["html_url"], report)
                self.assertIn("zizmor runs", report)

    def test_37_verifies_the_default_branch_before_deletion(self):
        self.push(self.sha)
        self.hook("post-receive", f"git update-ref refs/heads/trunk {self.base}")
        self.assertIn("Could not verify", self.invoke("land", status=2))
        self.assertEqual(self.base, self.head("trunk"))
        self.assertEqual(self.sha, self.head())

    def test_38_resumes_ci_after_the_api_disconnects(self):
        path = "/repos/a/b/rules/branches/trunk"
        self.routes[path] = None
        self.assertIn("resume", self.invoke("ci", status=75))
        self.assertEqual(self.sha, self.head())
        self.routes[path] = self.rules
        self.invoke("ci")

    def test_39_resumes_ci_after_a_connection_error(self):
        with socket.socket() as port:
            port.bind(("127.0.0.1", 0))
            self.env["GITHUB_API_URL"] = f"http://127.0.0.1:{port.getsockname()[1]}"
            self.assertIn("resume", self.invoke("ci", status=75))
        self.assertEqual("", self.head())

    def test_40_keeps_an_http_error_distinct_from_a_disconnect(self):
        del self.routes["/repos/a/b/rules/branches/trunk"]
        self.invoke("ci", status=2)

    def test_41_resumes_ci_after_a_socket_timeout(self):
        # A socket timeout comes from the kernel in a real run. Here the launcher sets one.
        self.routes["/repos/a/b"] = lambda: time.sleep(2) or {"default_branch": "trunk"}
        launcher = ("-c", "import runpy, socket, sys; socket.setdefaulttimeout(0.5); sys.argv = sys.argv[1:]; "
                          "runpy.run_path(sys.argv[0], run_name='__main__')", str(SCRIPT))
        self.assertIn("resume", self.invoke("ci", status=75, launcher=launcher))
        self.assertEqual("", self.head())

    def test_42_resumes_ci_after_a_truncated_response(self):
        self.routes["/repos/a/b"] = b'{"default_branch": "tr'
        self.assertIn("resume", self.invoke("ci", status=75))
        self.assertEqual("", self.head())

    def serve_tls(self, answer):
        with socket.create_server(("127.0.0.1", 0)) as listener:
            listener.settimeout(0.05)
            stop = Event()

            def serve():
                while not stop.is_set():
                    try:
                        client, _ = listener.accept()
                    except OSError:
                        continue
                    with client:
                        try:
                            answer(client)
                        except OSError:
                            pass

            thread = Thread(target=serve)
            thread.start()
            self.addCleanup(thread.join)
            self.addCleanup(stop.set)
            self.env["GITHUB_API_URL"] = f"https://127.0.0.1:{listener.getsockname()[1]}"
            return self.invoke("ci", status=2)

    def test_43_stops_on_a_certificate_that_the_client_does_not_trust(self):
        certificate = self.root / "api.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "2", "-subj", "/CN=127.0.0.1",
                        "-addext", "subjectAltName=IP:127.0.0.1", "-keyout", certificate, "-out", certificate],
                       check=True, capture_output=True)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(certificate)
        error = self.serve_tls(lambda client: context.wrap_socket(client, server_side=True).close())
        self.assertIn("API TLS error: ", error)
        self.assertIn("CERTIFICATE_VERIFY_FAILED", error)
        self.assertNotIn("refused", error)
        self.assertNotIn("resume", error)
        self.assertEqual("", self.head())

    def test_44_stops_on_a_handshake_that_the_server_interrupts(self):
        # The server reads the ClientHello and closes the socket. A second attempt can succeed.
        error = self.serve_tls(lambda client: client.recv(4096))
        self.assertIn("API TLS error: ", error)
        self.assertNotIn("refused", error)
        self.assertNotIn("resume", error)
        self.assertEqual("", self.head())


if __name__ == "__main__":
    main(verbosity=2)
