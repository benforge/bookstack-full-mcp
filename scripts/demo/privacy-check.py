"""Refuse the text of a demonstration film that shows a real address or a token.

Usage: python3 -I scripts/demo/privacy-check.py <capture>...

Each capture is a text file: the terminal text or the BookStack text that the
recorder read during the film. The check accepts e-mail addresses under
example.com only (RFC 2606). It refuses each string that has the shape of a
token. It prints the file, the line and the kind of each finding, never the
value. Exit code: 0 when all captures are clean, 1 when a capture has a
finding, 2 when a capture is missing or cannot be read.
"""

import re
import sys
from pathlib import Path

ADDRESS = re.compile(r"[A-Za-z0-9._%+-]+@((?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,})\b")
FICTITIOUS_DOMAIN = re.compile(r"(?:.+\.)?example\.com", re.I)

TOKENS = {
    "JSON Web Token": re.compile(r"\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*"),
    "API key": re.compile(r"\bsk-[A-Za-z0-9_-]{16,}"),
    "encrypted OAuth value": re.compile(r"\bdef50200[0-9a-f]{16,}"),
    "BookStack API token": re.compile(r"\b[A-Za-z0-9]{32}:[A-Za-z0-9]{32}\b"),
    "bearer token": re.compile(r"(?i)\bbearer\s+[A-Za-z0-9._~+/=-]{8,}"),
    "token parameter": re.compile(
        r"(?i)[?&#](?:code|token|access_token|refresh_token|id_token|client_secret)=[^&\s]+"),
    # A long string with lower case, upper case and digits: a random secret.
    # Hexadecimal hashes and UUIDs have no upper case, so they stay accepted.
    "random secret": re.compile(r"(?=[A-Za-z0-9_+/=-]*[a-z])(?=[A-Za-z0-9_+/=-]*[A-Z])"
                                r"(?=[A-Za-z0-9_+/=-]*[0-9])(?<![A-Za-z0-9_+/=-])[A-Za-z0-9_+/=-]{32,}"),
}


def findings(text):
    """Yield (line number, kind) for each real address and each token of the text."""
    for number, line in enumerate(text.splitlines(), start=1):
        for match in ADDRESS.finditer(line):
            if not FICTITIOUS_DOMAIN.fullmatch(match.group(1)):
                yield number, "real e-mail address"
        for kind, pattern in TOKENS.items():
            if pattern.search(line):
                yield number, kind


def main(paths):
    if not paths:
        print(__doc__.split("\n\n")[1], file=sys.stderr)
        return 2
    found = 0
    for path in paths:
        try:
            text = Path(path).read_text(encoding="utf-8")
        except (OSError, UnicodeDecodeError) as error:
            print(f"Cannot read the capture {path}: {error.__class__.__name__}.", file=sys.stderr)
            return 2
        for number, kind in findings(text):
            print(f"{path}:{number}: {kind}")
            found += 1
    if found:
        print(f"Privacy check: refused with {found} findings. Do not publish this film.")
        return 1
    files = "1 file" if len(paths) == 1 else f"{len(paths)} files"
    print(f"Privacy check: {files}, no address outside example.com, no token.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
