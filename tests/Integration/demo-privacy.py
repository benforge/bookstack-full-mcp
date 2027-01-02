"""Check the privacy check of the demonstration films on real and fictitious text."""

import importlib.util
import json
import re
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
Owner: morgan.lee@example.com
Operations shelf, {"token_type": "Bearer", "expires_in": 3600, "code": 200}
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
    "an access token in a JSON field": '{"access_token": "abc123def456ghi789jkl", "token_type": "Bearer"}',
    "a refresh token in an escaped JSON field": '"{\\"refresh_token\\":\\"abc123def456ghi789\\"}"',
    "a password in a JSON field": '{"email": "morgan.lee@example.com", "password": "Vq7rT2mK9pLxW3sN8dQa4zYb"}',
    # A JSON string can write each character as a JSON Unicode escape.
    "a password with a JSON Unicode escape": '{"password": "\\u0056q7rT2mK9pLxW3sN8dQa4zYb"}',
    "an access token with a JSON Unicode escape in its key": '{"\\u0061ccess_token": "abc123def456ghi789jkl"}',
    "an access token with a JSON Unicode escape in an escaped JSON field":
        '"{\\"access_token\\":\\"\\\\u0061bc123def456ghi789jkl\\"}"',
    "an address with a JSON Unicode escape": '{"owner": "pat.doe\\u0040gmail.com"}',
}


def wrapped(line, columns=20):
    """The line as a terminal of the given width shows it: cut in rows."""
    return "\n".join(line[start:start + columns] for start in range(0, len(line), columns))


# A terminal cuts a long line in rows. Each row alone has no finding.
CUT = {
    "an address cut after the @ sign": "Signed in as pat.doe@\ngmail.com",
    "an address cut in its domain": "Signed in as pat.doe@gm\nail.com",
    "an address outside example.com cut after example.com": "Mail lee@example.com\n.mailer.net",
    "a JSON Web Token cut at column 20": wrapped(REFUSED["a JSON Web Token"]),
    "an encrypted OAuth code cut at column 20": wrapped(REFUSED["an encrypted OAuth code"]),
    "a bearer token cut after the word Bearer": "Authorization: Bearer\nabc123def456ghi789jkl",
    # A JSON field can have its key, its colon and its value on three lines.
    "an access token in a JSON field on three lines": '"access_token"\n:\n"abc123def456ghi789jkl"',
    "a password in an indented JSON field on three lines": '  "password"\n    :\n      "Vq7rT2mK9pLxW3sN8dQa4zYb"',
    "a refresh token whose value the terminal cuts after the colon line": '"refresh_token"\n:\n"abc123\ndef456ghi789"',
    "a secret field in a Claude Code tool result frame": '⎿  {"client_secret"\n   :\n   "abc123def456ghi789jkl"}',
    "a JSON Web Token cut at column 10": wrapped(REFUSED["a JSON Web Token"], 10),
    "a JSON Unicode escape cut by the terminal": '{"password": "\\u00\n56q7rT2mK9pLxW3sN8dQa4zYb"}',
}

# The recorder separates two screens of the terminal with a line that has only a NUL character. A key at the end of
# one screen and a value at the start of the next screen are not one field.
SCREENS = '"access_token"\n\0\n: "abc123def456ghi789jkl"'

# The keys of the secret fields.
SECRET_KEYS = ["access_token", "refresh_token", "id_token", "client_secret", "api_key", "password", "secret", "token",
               "code"]
# A secret field refuses each non-empty string value, whatever its characters. Each value is written as in a JSON text.
SECRET_VALUES = {
    "a passphrase of four short words": "alpha beta gamma delta",
    "a value with an apostrophe": "it's Vq7rT2",
    "a first character outside the Basic Multilingual Plane": "\U0001f600q7rT2mK9pLxW3sN8dQa4zYb",
    "a first character as a JSON surrogate pair": "\\ud83d\\ude00q7rT2mK9pLxW3sN8dQa4zYb",
    "a first character as a lone JSON surrogate": "\\ud83dq7rT2mK9pLxW3sN8dQa4zYb",
    "a value of one character": "x",
}
# A field with an empty string, a number, an object or a list is not a secret value.
NOT_SECRET_VALUES = {
    "an empty string": '""',
    "a number": "12345678",
    "an object": '{"set": true}',
    "a list": '["alpha beta"]',
}


def one_line(key, value):
    return f'{{"{key}": {value}}}'


def three_lines(key, value):
    return f'  "{key}"\n    :\n      {value}'


def escaped(key, value):
    """The field in an escaped JSON text, in a JSON string."""
    return '"' + one_line(key, value).replace("\\", "\\\\").replace('"', '\\"') + '"'


LAYOUTS = {"on one line": one_line, "on three lines": three_lines, "in an escaped JSON text": escaped}


def unicode_escapes(text):
    """The text with each character as a JSON Unicode escape."""
    return "".join(f"\\u{ord(character):04x}" for character in text)


# The spellings of a key in a JSON text.
KEY_SPELLINGS = {
    "in clear": lambda key: key,
    "with its first letter as a JSON Unicode escape": lambda key: unicode_escapes(key[0]) + key[1:],
    "with all its characters as JSON Unicode escapes": unicode_escapes,
}
# A quote that an escape writes, at the start of a string value: it is a character of the value, it does not close it
# (RFC 8259, section 7). The last three are the same escapes, escaped once more.
QUOTE_ESCAPES = ['\\"', "\\u0022", "\\u0027", '\\\\\\"', "\\\\u0022", "\\\\u0027"]
# The characters after the quote: words, or the end of a field or of an object, as if the value closed there.
QUOTE_TAILS = ["quiet harbor", ", quiet harbor", "} quiet harbor"]
ESCAPED_QUOTE_VALUES = [f'"{escape}{tail}"' for escape in QUOTE_ESCAPES for tail in QUOTE_TAILS]


def escape_json_text(text):
    """The text as a JSON string: an escaped JSON text."""
    return '"' + text.replace("\\", "\\\\").replace('"', '\\"') + '"'


def secret_fields(value):
    """Yield (form, text) for a field of each secret key with the value, in each spelling of the key, in a JSON text
    escaped zero, one or two times, on one line and on three lines."""
    for key in SECRET_KEYS:
        for spelling, spell in KEY_SPELLINGS.items():
            text = one_line(spell(key), value)
            for depth in range(3):
                yield f"{key} {spelling}, escaped {depth} times, on one line", text
                three_lines_text = text.replace(": ", "\n    :\n      ", 1)
                yield f"{key} {spelling}, escaped {depth} times, on three lines", three_lines_text
                text = escape_json_text(text)


def load_check():
    """The privacy check as a module, to test its decoding of the JSON escapes."""
    # No __pycache__ folder in scripts/demo.
    sys.dont_write_bytecode = True
    spec = importlib.util.spec_from_file_location("privacy_check", CHECK)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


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
        for kind, line in {**REFUSED, **CUT}.items():
            with self.subTest(kind=kind):
                result = self.run_check(CLEAN, CLEAN + line + "\n")
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertRegex(result.stdout, r"capture-1\.txt:8: ")
                self.assertNotIn("capture-0.txt", result.stdout)

    def test_refuses_each_non_empty_string_value_of_a_secret_field(self):
        for key in SECRET_KEYS:
            for kind, value in SECRET_VALUES.items():
                for layout, field in LAYOUTS.items():
                    with self.subTest(key=key, kind=kind, layout=layout):
                        result = self.run_check(CLEAN + field(key, f'"{value}"') + "\n")
                        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                        self.assertRegex(result.stdout, r"capture-0\.txt:8: secret field")
                        for word in re.findall(r"[A-Za-z0-9]{4,}", value):
                            self.assertNotIn(word, result.stdout + result.stderr)

    def test_accepts_a_secret_field_without_a_string_value(self):
        for key in SECRET_KEYS:
            for kind, value in NOT_SECRET_VALUES.items():
                for layout, field in LAYOUTS.items():
                    with self.subTest(key=key, kind=kind, layout=layout):
                        result = self.run_check(CLEAN + field(key, value) + "\n")
                        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def check_fields(self, values):
        """Run the check once on the field of each form with each value. Give the forms and the captures refused."""
        cases = [(f"{form}, value {value}", text) for value in values for form, text in secret_fields(value)]
        result = self.run_check(*(CLEAN + text + "\n" for _, text in cases))
        refused = {int(number) for number in re.findall(r"/capture-(\d+)\.txt:\d+: ", result.stdout)}
        return result, [(case, number in refused) for number, (case, _) in enumerate(cases)]

    def test_refuses_a_secret_value_that_starts_with_an_escaped_quote(self):
        result, cases = self.check_fields(ESCAPED_QUOTE_VALUES)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertEqual(len(cases), 9 * 3 * 3 * 2 * 18)
        for case, refused in cases:
            with self.subTest(case=case):
                self.assertTrue(refused)
        self.assertRegex(result.stdout, r"capture-0\.txt:8: secret field")
        for word in ("quiet", "harbor"):
            self.assertNotIn(word, result.stdout + result.stderr)

    def test_accepts_a_secret_field_without_a_string_value_in_each_spelling_of_its_key(self):
        result, cases = self.check_fields(NOT_SECRET_VALUES.values())
        self.assertEqual(len(cases), 9 * 3 * 3 * 2 * 4)
        for case, refused in cases:
            with self.subTest(case=case):
                self.assertFalse(refused)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_decodes_a_json_surrogate_pair_as_one_character(self):
        check = load_check()
        for text in ['"\\ud83d\\ude00"', '"\\uD83D\\uDE00"', '"a\\ud83d\\ude00b"', '"\\\\ud83d\\\\ude00"']:
            with self.subTest(text=text):
                decoded, positions = check.decode_once(text)
                self.assertEqual(decoded, '"' + json.loads(text) + '"')
                self.assertEqual(len(positions), len(decoded))

    def test_decodes_a_lone_json_surrogate_as_one_character_that_is_not_a_space(self):
        check = load_check()
        for text in ['"\\ud83dq"', '"\\ude00q"', '"\\ude00\\ud83dq"']:
            with self.subTest(text=text):
                decoded, positions = check.decode_once(text)
                self.assertEqual(len(decoded), text.count("\\u") + 3)
                self.assertNotRegex(decoded, r"\s")
                self.assertEqual(len(positions), len(decoded))

    def test_reads_each_screen_apart(self):
        result = self.run_check(CLEAN + SCREENS + "\n")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_does_not_print_the_refused_value(self):
        for kind, line in {**REFUSED, **CUT}.items():
            with self.subTest(kind=kind):
                result = self.run_check(line)
                value = max(re.findall(r'[^\s"\\{}:,]+', line.replace("\n", "")), key=len)
                self.assertNotIn(value[8:], result.stdout + result.stderr)

    def test_refuses_an_empty_capture(self):
        for text in ["", "\n\n  \n"]:
            with self.subTest(text=text):
                result = self.run_check(CLEAN, text)
                self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
                self.assertIn("capture-1.txt is empty", result.stderr)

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
