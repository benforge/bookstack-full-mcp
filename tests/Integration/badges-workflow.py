"""Protect the single publication step and the sources of the ten badges."""
import io
import json
import os
import subprocess
import tempfile
import zipfile
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from threading import Thread
from unittest import TestCase, main

import yaml

ROOT = Path(__file__).resolve().parents[2]


def workflow(name):
    return yaml.load((ROOT / f".github/workflows/{name}.yml").read_text(), Loader=yaml.BaseLoader)


class Badges(TestCase):
    def test_only_main_publishes_to_the_badges_branch(self):
        spec = workflow("badges")
        self.assertEqual(spec["on"], {"push": {"branches": ["main"]}, "schedule": [{"cron": "37 * * * *"}],
                                      "workflow_dispatch": ""})
        self.assertEqual(set(spec["jobs"]), {"calculate", "publish"})
        job = spec["jobs"]["publish"]
        self.assertEqual(job["needs"], "calculate")
        self.assertEqual(job["if"], "github.ref == 'refs/heads/main' && needs.calculate.outputs.main == 'true'")
        [step] = job["steps"]
        self.assertEqual(set(step), {"name", "run", "env"})
        self.assertEqual(step["env"], {"GH_TOKEN": "${{ github.token }}"})
        script = step["run"].splitlines()
        self.assertEqual(script[0], '[[ "$GITHUB_REF" == refs/heads/main ]]')
        self.assertEqual([line for line in script if "push" in line], ['git push origin HEAD:refs/heads/badges'])

    def test_collects_results_without_running_checks(self):
        job = workflow("badges")["jobs"]["calculate"]
        self.assertEqual(job["permissions"], {"contents": "read", "actions": "read"})
        self.assertIn("python3 scripts/collect-badges.py", [step.get("run") for step in job["steps"]])
        for file, key, prefix in (("badges", "calculate", "badges-"), ("composer", "check", "check-"),
                                  ("composer", "mutation", "mutation-"), ("conformance", "conformance", "profile-")):
            steps = workflow(file)["jobs"][key]["steps"]
            [upload] = [step for step in steps if step.get("uses", "").startswith("actions/upload-artifact@")]
            self.assertTrue(upload["with"]["name"].startswith(prefix))
            self.assertEqual(upload["with"]["if-no-files-found"], "error")


def measurement(value):
    archive = io.BytesIO()
    with zipfile.ZipFile(archive, "w") as file:
        file.writestr("measurement.json", json.dumps(value))
    return archive.getvalue()


class Measurements(TestCase):
    def setUp(self):
        self.sha = "a" * 40
        self.run_info = {"head_sha": self.sha, "head_branch": "main", "event": "push", "status": "completed",
                         "run_attempt": 1, "conclusion": "success"}
        self.runs = [dict(self.run_info, id=1, head_branch="DEV-1")]
        self.checks = [{"name": f"check-{key}-1", "id": index, "expired": False}
                       for index, key in enumerate(("locked", "lowest", "latest"))]
        self.check = measurement({"coverage": [1, 1], "phpstan": True, "tests": True, "insights": [[9, 10]] * 4})
        self.archives = {item["id"]: self.check for item in self.checks}
        self.jobs = [{"name": f"Composer harness (PHP 8.5, {key})", "conclusion": "success", "steps": []}
                     for key in ("locked", "lowest", "latest")]
        self.responses = {
            "workflows/composer.yml/runs": {"workflow_runs": self.runs},
            "workflows/conformance.yml/runs": {"workflow_runs": []},
            "runs/1/jobs": {"jobs": self.jobs},
            "runs/1/artifacts": {"artifacts": self.checks},
        }
        fixture = self

        class Api(BaseHTTPRequestHandler):
            def do_GET(self):
                path = self.path.split("?")[0].split("/actions/")[-1]
                if "event=schedule" in self.path:
                    body = b'{"workflow_runs":[]}'
                elif path.startswith("artifacts/"):
                    body = fixture.archives[int(path.split("/")[1])]
                else:
                    body = json.dumps(fixture.responses.get(path, {})).encode()
                self.send_response(200)
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        self.server = HTTPServer(("127.0.0.1", 0), Api)
        self.addCleanup(self.server.server_close)
        thread = Thread(target=self.server.serve_forever)
        thread.start()
        self.addCleanup(thread.join)
        self.addCleanup(self.server.shutdown)

    def collect(self):
        with tempfile.TemporaryDirectory() as work:
            subprocess.run(["python3", ROOT / "scripts/collect-badges.py"], cwd=work, check=True,
                           env=dict(os.environ, GITHUB_API_URL=f"http://127.0.0.1:{self.server.server_port}",
                                    GH_TOKEN="fixture", GITHUB_SHA=self.sha, GITHUB_REPOSITORY="owner/repo"))
            return json.loads((Path(work) / "badges.json").read_text())

    def test_reads_a_reused_commit_but_never_falls_back_after_a_failure(self):
        self.runs.insert(0, dict(self.run_info, id=2))
        step = {"name": "Install dependencies and run the harness in a disposable copy", "conclusion": "skipped"}
        self.responses["runs/2/jobs"] = {"jobs": [dict(job, steps=[step]) for job in self.jobs]}
        badges = self.collect()
        self.assertEqual(badges["coverage"][1], "100.00%")
        self.assertEqual(badges["routes"][2], "green")
        self.assertEqual(badges["mutation"][2], "red")
        self.runs[0]["conclusion"] = "cancelled"
        self.assertEqual(self.collect()["coverage"][2], "red")
        self.runs.pop(0)
        self.responses["runs/1/jobs"] = {"jobs": []}
        self.assertEqual(self.collect()["coverage"][2], "red")
        self.responses["runs/1/jobs"] = {"jobs": self.jobs}
        self.archives[0] = b"invalid"
        self.assertEqual(self.collect()["phpstan"][2], "red")

    def test_skips_unfinished_runs_of_the_same_commit(self):
        badges = self.collect()
        self.assertEqual(badges["coverage"][1], "100.00%")
        self.runs.insert(0, dict(self.run_info, id=2, status="in_progress", conclusion=None))
        self.assertEqual(self.collect(), badges)
        self.runs.pop()
        self.assertEqual(self.collect()["coverage"][2], "red")

    def test_only_locked_runs_again(self):
        badges = self.collect()
        self.runs[0]["run_attempt"] = 2
        self.checks.insert(0, {"name": "check-locked-2", "id": 3, "expired": False})
        self.checks.append({"name": "check-lowest-3", "id": 4, "expired": False})
        self.archives.update({0: b"invalid", 3: self.check, 4: b"invalid"})
        self.assertEqual(self.collect(), badges)

    def test_only_one_profile_runs_again(self):
        profiles = list(json.loads((ROOT / "tests/Conformance/profiles.json").read_text()))
        self.responses["workflows/conformance.yml/runs"]["workflow_runs"] = [dict(self.run_info, id=2, run_attempt=2)]
        self.responses["runs/2/jobs"] = {"jobs": [
            {"name": f"MCP conformance ({key})", "conclusion": "success", "steps": []} for key in profiles
        ]}
        artifacts = [{"name": f"profile-{key}-1", "id": index, "expired": False}
                     for index, key in enumerate(profiles, start=5)]
        artifacts.append({"name": f"profile-{profiles[0]}-2", "id": 8, "expired": False})
        self.responses["runs/2/artifacts"] = {"artifacts": artifacts}
        for item in artifacts:
            self.archives[item["id"]] = measurement({"passed": item["id"] != 5})
        self.assertEqual(self.collect()["mcp"][1], "passed")


if __name__ == "__main__":
    main()
