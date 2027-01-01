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


class Measurements(TestCase):
    def test_reads_a_reused_commit_but_never_falls_back_after_a_failure(self):
        sha = "a" * 40
        run = {"head_sha": sha, "head_branch": "main", "event": "push", "status": "completed",
               "run_attempt": 1, "conclusion": "success"}
        jobs = [{"name": f"Composer harness (PHP 8.5, {key})", "conclusion": "success",
                 "steps": [{"name": "Install dependencies and run the harness in a disposable copy",
                            "conclusion": "skipped"}]} for key in ("locked", "lowest", "latest")]
        archive = io.BytesIO()
        with zipfile.ZipFile(archive, "w") as file:
            file.writestr("measurement.json", json.dumps({"coverage": [1, 1], "phpstan": True, "tests": True,
                                                         "insights": [[9, 10]] * 4}))
        responses = {
            "workflows/composer.yml/runs": {"workflow_runs": [dict(run, id=2), dict(run, id=1, head_branch="DEV-1")]},
            "runs/2/jobs": {"jobs": jobs},
            "runs/1/jobs": {"jobs": [dict(job, steps=[]) for job in jobs]},
            "runs/1/artifacts": {"artifacts": [{"name": f"check-{key}-1", "id": index, "expired": False}
                                               for index, key in enumerate(("locked", "lowest", "latest"))]},
        }

        class Api(BaseHTTPRequestHandler):
            def do_GET(self):
                path = self.path.split("?")[0].split("/actions/")[-1]
                if "event=schedule" in self.path:
                    body = b'{"workflow_runs":[]}'
                elif path in invalid:
                    body = b"invalid"
                elif path.startswith("artifacts/"):
                    body = archive.getvalue()
                else:
                    body = json.dumps(responses.get(path, {})).encode()
                self.send_response(200)
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        invalid = set()
        responses["workflows/conformance.yml/runs"] = {"workflow_runs": []}
        with HTTPServer(("127.0.0.1", 0), Api) as server, tempfile.TemporaryDirectory() as work:
            thread = Thread(target=server.serve_forever)
            thread.start()
            try:
                def collect():
                    subprocess.run(["python3", ROOT / "scripts/collect-badges.py"], cwd=work, check=True,
                                   env=dict(os.environ, GITHUB_API_URL=f"http://127.0.0.1:{server.server_port}",
                                            GH_TOKEN="fixture", GITHUB_SHA=sha, GITHUB_REPOSITORY="owner/repo"))
                    return json.loads((Path(work) / "badges.json").read_text())

                badges = collect()
                self.assertEqual(badges["coverage"][1], "100.00%")
                self.assertEqual(badges["routes"][2], "green")
                self.assertEqual(badges["mutation"][2], "red")
                runs = responses["workflows/composer.yml/runs"]["workflow_runs"]
                pending = dict(run, id=3, status="in_progress", conclusion=None)
                runs.insert(0, pending)
                self.assertEqual(collect(), badges)
                runs[:] = [pending]
                self.assertEqual(collect()["coverage"][2], "red")
                runs[:] = [dict(run, id=2, conclusion="cancelled"), dict(run, id=1, head_branch="DEV-1")]
                self.assertEqual(collect()["coverage"][2], "red")
                runs.pop(0)
                previous = responses.pop("runs/1/jobs")
                responses["runs/1/jobs"] = {"jobs": []}
                self.assertEqual(collect()["coverage"][2], "red")
                responses["runs/1/jobs"] = previous

                # Only locked ran again. Ignore both its old result and a later attempt.
                runs[0]["run_attempt"] = 2
                checks = responses["runs/1/artifacts"]["artifacts"]
                checks.insert(0, {"name": "check-locked-2", "id": 3, "expired": False})
                checks.append({"name": "check-lowest-3", "id": 4, "expired": False})
                invalid.update({"artifacts/0/zip", "artifacts/4/zip"})
                with self.subTest(workflow="composer"):
                    self.assertEqual(collect(), badges)

                profiles = list(json.loads((ROOT / "tests/Conformance/profiles.json").read_text()))
                responses["workflows/conformance.yml/runs"]["workflow_runs"] = [dict(run, id=4, run_attempt=2)]
                responses["runs/4/jobs"] = {"jobs": [
                    {"name": f"MCP conformance ({key})", "conclusion": "success", "steps": []} for key in profiles
                ]}
                responses["runs/4/artifacts"] = {"artifacts": [
                    {"name": f"profile-{key}-1", "id": index, "expired": False}
                    for index, key in enumerate(profiles, start=5)
                ] + [{"name": f"profile-{profiles[0]}-2", "id": 8, "expired": False}]}
                invalid.add("artifacts/5/zip")
                archive = io.BytesIO()
                with zipfile.ZipFile(archive, "w") as file:
                    file.writestr("measurement.json", '{"passed":true}')
                with self.subTest(workflow="conformance"):
                    self.assertEqual(collect()["mcp"][1], "passed")

                archive = io.BytesIO(b"invalid")
                self.assertEqual(collect()["phpstan"][2], "red")
            finally:
                server.shutdown()
                thread.join()


if __name__ == "__main__":
    main()
