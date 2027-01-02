"""Refuse the text of a demonstration film that shows a real address or a token.

Usage: python3 -I scripts/demo/privacy-check.py <capture>...

Each capture is a text file: the terminal text or the BookStack text that the
recorder read during the film. The check accepts e-mail addresses under
example.com only (RFC 2606). It refuses each string that has the shape of a
token, and each secret field of a JSON text with a string value that is not
empty, for example "access_token" or "password".

A terminal cuts a long line in rows. So the check also reads each line
together with the next line, with and without a space between them, and
refuses an address or a token that the cut hides. It also reads all the lines
of one screen as one text, without their indentation and frame: a JSON field
can have its key, its colon and its value on three lines.

The recorder writes one screen after the other, with a line that has only a
NUL character between two screens. The check does not join two screens.

A JSON string can write a character as an escape, for example \\u0061 for
"a", or a pair of surrogates for a character outside the Basic Multilingual
Plane. The check decodes the escapes of each line and of each screen, also the
escapes of an escaped JSON text, before it searches. A quote that comes from an
escape, for example \\" or \\u0022, is a character of the string: it does not
close the string (RFC 8259, section 7). So the check refuses a value that
starts with an escaped quote.

It prints the file, the line and the kind of each finding, never the value.
Exit code: 0 when all captures are clean, 1 when a capture has a finding, 2
when a capture is missing, cannot be read or is empty.
"""

import re
import sys
from bisect import bisect_right
from pathlib import Path
from typing import NamedTuple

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
    # A JSON field, also escaped in a JSON string, or a "name: value" pair. Each string value of a JSON field is
    # refused, whatever its characters: only an empty value is not (see empty_value). The group is the opening quote.
    "secret field": re.compile(
        r"(?i)\\?[\"'](?:access_token|refresh_token|id_token|client_secret|api_key|password|secret|token|code)"
        r"\\?[\"']\s*:\s*(\\?[\"'])."
        r"|\b(?:access_token|refresh_token|id_token|client_secret)\b\s*[:=]\s*[^\s\"',}&]{6,}"),
    # A long string with lower case, upper case and digits: a random secret.
    # Hexadecimal hashes and UUIDs have no upper case, so they stay accepted.
    "random secret": re.compile(r"(?=[A-Za-z0-9_+/=-]*[a-z])(?=[A-Za-z0-9_+/=-]*[A-Z])"
                                r"(?=[A-Za-z0-9_+/=-]*[0-9])(?<![A-Za-z0-9_+/=-])[A-Za-z0-9_+/=-]{32,}"),
}

# The kinds that the check also searches in the joined lines of one screen. An address and a random secret are not
# in this list: words of two lines without a space between them can look like them.
JOINED_KINDS = [kind for kind in TOKENS if kind != "random secret"]

SCREEN_SEPARATOR = "\0"
# The indentation and the frame of a line on the screen, for example the "⎿" of a Claude Code tool result.
FRAME = re.compile(r"^[\s\u2500-\u257f\u23bf]+|[\s\u2500-\u257f\u23bf]+$")
# A character outside the Basic Multilingual Plane is a pair of surrogates: two escapes for one character.
ESCAPE = re.compile(r'\\u([dD][89abAB][0-9A-Fa-f]{2})\\u([dD][c-fC-F][0-9A-Fa-f]{2})'
                    r'|\\(?:u([0-9A-Fa-f]{4})|(["\\/])|[bfnrt])')
SURROGATES = range(0xD800, 0xE000)
# An escaped JSON text in a JSON string escapes its escapes again: decode up to this number of times.
DECODE_ROUNDS = 4


def empty_value(match, levels):
    """True when the secret field of the match has an empty string value.

    The closing quote of an empty value is just after its opening quote, and at the same level: a quote that comes
    from more escapes than the opening quote, or from fewer, is not its closing quote.
    """
    quote = match.group(1)
    if quote is None:
        return False
    start, end = match.span(1)
    closing = slice(end, end + len(quote))
    return match.string[closing] == quote and levels[closing] == levels[start:end]


def matches(text, levels, kinds=None):
    """Yield (match, kind) for each real address and each token of the text.

    The levels give, for each character of the text, the number of escapes that it comes from.
    """
    if kinds is None:
        for match in ADDRESS.finditer(text):
            if not FICTITIOUS_DOMAIN.fullmatch(match.group(1)):
                yield match, "real e-mail address"
    for kind, pattern in TOKENS.items():
        if kinds is None or kind in kinds:
            for match in pattern.finditer(text):
                if not (kind == "secret field" and empty_value(match, levels)):
                    yield match, kind


def decoded(escape):
    """The character of a JSON escape, as json.loads decodes it.

    A control character or a line break becomes a space, so that the decoded text keeps its lines. A surrogate without
    its pair becomes the replacement character: it is a character of the string, not a space that cuts it.
    """
    high, low, code, character = escape.groups()
    if high:
        return chr(0x10000 + (int(high, 16) - 0xD800) * 0x400 + int(low, 16) - 0xDC00)
    if code:
        character = chr(int(code, 16))
        if ord(character) in SURROGATES:
            return "�"
    character = character or " "
    return character if character.isprintable() else " "


def decode_once(text):
    """The text with its JSON escapes decoded, and the position in the text of each character of the result."""
    parts, positions, last = [], [], 0
    for escape in ESCAPE.finditer(text):
        parts.append(text[last:escape.start()])
        positions.extend(range(last, escape.start()))
        parts.append(decoded(escape))
        positions.append(escape.start())
        last = escape.end()
    parts.append(text[last:])
    positions.extend(range(last, len(text)))
    return "".join(parts), positions


class Decoding(NamedTuple):
    """A text, the position in the first text of each of its characters, and the level of each of its characters:
    the number of escapes that the character comes from, 0 for a character of the first text."""
    text: str
    positions: list
    levels: list


def decodings(text):
    """Yield the text, then each different decoding of its JSON escapes."""
    decoding = Decoding(text, list(range(len(text))), [0] * len(text))
    yield decoding
    for _ in range(DECODE_ROUNDS):
        decoded, inner = decode_once(decoding.text)
        if decoded == decoding.text:
            return
        # An escape has two characters or more, and each other character of the text stays one character: a
        # character of the result comes from an escape when the next character comes from two characters later or more.
        ends = inner[1:] + [len(decoding.text)]
        decoding = Decoding(decoded, [decoding.positions[start] for start in inner],
                            [decoding.levels[start] + (end - start > 1) for start, end in zip(inner, ends)])
        yield decoding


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
    """Yield the kind of each finding that starts in the first line and ends in the second line (two decodings)."""
    head, tail = first.text.rstrip(), second.text.lstrip()
    if not head or not tail:
        return
    head_levels, tail_levels = first.levels[:len(head)], second.levels[len(second.text) - len(tail):]
    kinds = set()
    for joined, levels in ((head + tail, head_levels + tail_levels),
                           (head + " " + tail, head_levels + [0] + tail_levels)):
        for match, kind in matches(joined, levels):
            if match.start() < len(head) and match.end() > len(joined) - len(tail) \
                    and hidden_by_cut(kind, head, tail, match.start()):
                kinds.add(kind)
    yield from sorted(kinds)


def line_findings(lines):
    """Yield (index, kind) for each finding of a line, and of a line with the next line (decodings of the lines)."""
    for index, line in enumerate(lines):
        for _, kind in matches(line.text, line.levels):
            yield index, kind
        if index + 1 < len(lines):
            for kind in cut_findings(line, lines[index + 1]):
                yield index, kind


def joined_findings(lines):
    """Yield (index, kind) for each token of the lines of one screen, joined without their indentation and frame."""
    parts = [FRAME.sub("", line) for line in lines]
    starts, length = [], 0
    for part in parts:
        starts.append(length)
        length += len(part)
    for text, positions, levels in decodings("".join(parts)):
        for match, kind in matches(text, levels, JOINED_KINDS):
            yield bisect_right(starts, positions[match.start()]) - 1, kind


def screens(lines):
    """Yield (index of the first line, lines) for each screen."""
    first = 0
    for index, line in enumerate(lines + [SCREEN_SEPARATOR]):
        if line == SCREEN_SEPARATOR:
            yield first, lines[first:index]
            first = index + 1


def findings(text):
    """Yield (line number, kind) for each real address and each token of the text."""
    found = set()
    for first, lines in screens(text.splitlines()):
        for index, kind in joined_findings(lines):
            found.add((first + index + 1, kind))
        # The lines as they are, then after each round of decoding.
        steps = [list(decodings(line)) for line in lines]
        for round_ in range(max(map(len, steps), default=0)):
            for index, kind in line_findings([step[min(round_, len(step) - 1)] for step in steps]):
                found.add((first + index + 1, kind))
    yield from sorted(found)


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
