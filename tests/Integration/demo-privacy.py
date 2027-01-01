"""Check the privacy check of the demonstration films on real and fictitious text."""

import subprocess
import sys
import tempfile
from pathlib import Path
from unittest import TestCase, main

ROOT = Path(__file__).resolve().parents[2]
CHECK = ROOT / "scripts/demo/privacy-check.py"

CLEAN = """\
Morgan Lee <morgan.lee@example.com> opened the Operations shelf.
Support desk: help@support.example.com
http://127.0.0.1:8044/books/disaster-recovery/page/restore-procedure
Commit d2f7f483dc114ecbbcb01fdfc8952f65b72c108b, request 0b9f4c3e-5d1a-4f7e-9a40-2c6b1f0e8d77
Tool call: bookstack_search_tags {"tag_name": "Status", "tag_value": "Draft"}
"""

# Each value is fake, but has the shape of a real address or token.
REFUSED = {
    "a real address": "Signed in as pat.doe@gmail.com",
    "a real address in capitals": "Owner: ADMIN@ADMIN.COM",
    "a domain that only starts with example.com": "Mail lee@example.com.mailer.net",
    "a domain that only ends with example.com": "Mail lee@notexample.com",
    "a JSON Web Token": "eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiIzIiwiYXVkIjoieCJ9.c2lnbmF0dXJlX3ZhbHVl",
    "an Anthropic key": "key sk-ant-oat01-AbCdEf0123456789_xyz-AbCdEf0123456789",
    "an encrypted OAuth code": "code def50200a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6",
    "a BookStack API token": "Token Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4z:Zy4xWv1uTs8rQp5oNm2lKj9iHg6fEd3c",
    "a bearer token": "Authorization: Bearer abc123def456ghi789jkl",
    "a token parameter": "http://127.0.0.1/callback?access_token=abcdef123456",
    "an authorization code parameter": "http://localhost:4567/callback?code=a1b2c3d4&state=x",
    "a random secret": "secret Q2x1ZGVDb2RlRGVtb1NlY3JldDEyMzQ1Njc4OTA",
}


class PrivacyCheck(TestCase):
    def run_check(self, *texts):
        with tempfile.TemporaryDirectory() as folder:
            paths = []
            for number, content in enumerate(texts):
                path = Path(folder) / f"capture-{number}.txt"
                path.write_text(content, encoding="utf-8")
                paths.append(str(path))
            return subprocess.run([sys.executable, "-I", str(CHECK), *paths],
                                  capture_output=True, text=True, check=False)

    def test_accepts_fictitious_addresses_and_plain_identifiers(self):
        result = self.run_check(CLEAN)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "Privacy check: 1 file, no address outside example.com, no token.")

    def test_refuses_a_real_address_or_a_token(self):
        for kind, line in REFUSED.items():
            with self.subTest(kind=kind):
                result = self.run_check(CLEAN, CLEAN + line + "\n")
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertRegex(result.stdout, r"capture-1\.txt:6: ")
                self.assertNotIn("capture-0.txt", result.stdout)

    def test_does_not_print_the_refused_value(self):
        for kind, line in REFUSED.items():
            with self.subTest(kind=kind):
                result = self.run_check(line)
                value = line.split()[-1]
                self.assertNotIn(value[8:], result.stdout + result.stderr)

    def test_accepts_the_data_of_the_demonstrations(self):
        data = [ROOT / "scripts/demo/company.json", ROOT / "scripts/demo/incident-notes.md"]
        result = subprocess.run([sys.executable, "-I", str(CHECK), *map(str, data)],
                                capture_output=True, text=True, check=False)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("Privacy check: 2 files", result.stdout)

    def test_fails_closed_without_a_readable_capture(self):
        result = subprocess.run([sys.executable, "-I", str(CHECK), str(ROOT / "missing-capture.txt")],
                                capture_output=True, text=True, check=False)
        self.assertEqual(result.returncode, 2)
        result = subprocess.run([sys.executable, "-I", str(CHECK)], capture_output=True, text=True, check=False)
        self.assertEqual(result.returncode, 2)


if __name__ == "__main__":
    main()
