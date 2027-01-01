"""Refuse the text of a demonstration film that shows a real address or a token.

Usage: python3 -I scripts/demo/privacy-check.py <capture>...

Each capture is a text file: the terminal text or the BookStack text that the
recorder read during the film. The check accepts e-mail addresses under
example.com only (RFC 2606). It refuses each string that has the shape of a
token, and each secret field of a JSON text, for example "access_token".

A terminal cuts a long line in rows. So the check also reads each line
together with the next line, with and without a space between them, and
refuses an address or a token that the cut hides.

It prints the file, the line and the kind of each finding, never the value.
Exit code: 0 when all captures are clean, 1 when a capture has a finding, 2
when a capture is missing, cannot be read or is empty.
"""

import re
import sys
from pathlib import Path

ADDRESS = re.compile(r"[A-Za-z0-9._%+-]+@((?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,})\b")
FICTITIOUS_DOMAIN = re.compile(r"(?:.+\.)?example\.com", re.I)

TOKENS = {
    # The header and the payload are enough: a cut row can hide the signature.
    "JSON Web Token": re.compile(r"\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}"),
    "API key": re.compile(r"\bsk-[A-Za-z0-9_-]{16,}"),
    "encrypted OAuth value": re.compile(r"\bdef50200[0-9a-f]{16,}"),
    "BookStack API token": re.compile(r"\b[A-Za-z0-9]{32}:[A-Za-z0-9]{32}\b"),
    "bearer token": re.compile(r"(?i)\bbearer\s+[A-Za-z0-9._~+/=-]{8,}"),
    "token parameter": re.compile(
        r"(?i)[?&#](?:code|token|access_token|refresh_token|id_token|client_secret)=[^&\s]+"),
    # A JSON field, also escaped in a JSON string, or a "name: value" pair.
    "secret field": re.compile(
        r"(?i)\\?[\"'](?:access_token|refresh_token|id_token|client_secret|api_key|password|secret|token|code)"
        r"\\?[\"']\s*:\s*\\?[\"'][^\"'\\\s]{6,}"
        r"|\b(?:access_token|refresh_token|id_token|client_secret)\b\s*[:=]\s*[^\s\"',}&]{6,}"),
    # A long string with lower case, upper case and digits: a random secret.
    # Hexadecimal hashes and UUIDs have no upper case, so they stay accepted.
    "random secret": re.compile(r"(?=[A-Za-z0-9_+/=-]*[a-z])(?=[A-Za-z0-9_+/=-]*[A-Z])"
                                r"(?=[A-Za-z0-9_+/=-]*[0-9])(?<![A-Za-z0-9_+/=-])[A-Za-z0-9_+/=-]{32,}"),
}


def matches(text):
    """Yield (match, kind) for each real address and each token of the text."""
    for match in ADDRESS.finditer(text):
        if not FICTITIOUS_DOMAIN.fullmatch(match.group(1)):
            yield match, "real e-mail address"
    for kind, pattern in TOKENS.items():
        for match in pattern.finditer(text):
            yield match, kind


def is_fictitious_address(text):
    match = ADDRESS.fullmatch(text)
    return match is not None and FICTITIOUS_DOMAIN.fullmatch(match.group(1)) is not None


def looks_random(text):
    return all(re.search(kind, text) for kind in ("[a-z]", "[A-Z]", "[0-9]"))


def hidden_by_cut(kind, head, tail, start):
    """True when the finding that starts at start in the joined lines can be a cut value."""
    part = (head + tail)[start:len(head)]
    # A fictitious address at the end of a line, then a new word: a real line break.
    if kind == "real e-mail address":
        return not (is_fictitious_address(part) and tail[0] not in ".-")
    # An identifier or a URL at the end of a line, then a word with a capital letter: no secret.
    if kind == "random secret":
        return looks_random(part)
    return True


def cut_findings(first, second):
    """Yield the kind of each finding that starts in the first line and ends in the second line."""
    head, tail = first.rstrip(), second.lstrip()
    if not head or not tail:
        return
    kinds = set()
    for joined in (head + tail, head + " " + tail):
        for match, kind in matches(joined):
            if match.start() < len(head) and match.end() > len(joined) - len(tail) \
                    and hidden_by_cut(kind, head, tail, match.start()):
                kinds.add(kind)
    yield from sorted(kinds)


def findings(text):
    """Yield (line number, kind) for each real address and each token of the text."""
    lines = text.splitlines()
    for number, line in enumerate(lines, start=1):
        for _, kind in matches(line):
            yield number, kind
        if number < len(lines):
            for kind in cut_findings(line, lines[number]):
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
        if not text.strip():
            print(f"The capture {path} is empty: the recorder read nothing.", file=sys.stderr)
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
