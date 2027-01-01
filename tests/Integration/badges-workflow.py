"""Protect the single publication step and the sources of the ten badges."""
from pathlib import Path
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


if __name__ == "__main__":
    main()
