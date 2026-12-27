"""Check the commits of a push or pull request in a checkout with full history."""

import json
import os
import re
import subprocess
import sys
from pathlib import Path

IDENTITY = "benforge <101741234+benforge@users.noreply.github.com>"
TERM = re.compile(r"\b(?:DEV-[0-9]+|(?i:Paperclip)|CTO|(?:Dev|Auditeur)\s+(?:Claude|Codex))\b")
COAUTHOR = re.compile(r"^(Co-Authored-By)[ \t]*:.*", re.IGNORECASE | re.MULTILINE)
# Ask Git for the trailer keys only. Keep the names and addresses out of the log.
FORMAT = "%h%n%an <%ae>%n%cn <%ce>%n%(trailers:key=Co-Authored-By,keyonly,separator=%x2C)%n%B"


def revisions(event, payload):
    default = payload["repository"]["default_branch"]
    upstream = f"^refs/remotes/origin/{default}"
    if event == "pull_request":
        request = payload["pull_request"]
        return [request["head"]["sha"], "^" + request["base"]["sha"], upstream]

    # On a push to the default branch its remote ref already includes the push.
    after = payload["after"]
    if payload["ref"] != f"refs/heads/{default}":
        return [after, upstream]
    if payload["before"] == "0" * 40:
        return [after]
    return [after, "^" + payload["before"]]


def violations(record):
    sha, author, committer, trailers, message = record.split("\n", 4)
    for role, value in (("author", author), ("committer", committer)):
        if value != IDENTITY:
            yield f"{sha} has an unexpected {role}."
    # Git only recognizes trailers in the final paragraph.
    keys = COAUTHOR.findall(message)
    if keys or trailers:
        yield f"{sha} has a forbidden co-author key ({', '.join(keys) or trailers})."
        message = COAUTHOR.sub("", message)
    # Treat underscores as word separators and report wrapped names on one line.
    for term in TERM.findall(message.replace("_", " ")):
        yield f"{sha} contains {' '.join(term.split())}."


def main():
    payload = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text(encoding="utf-8"))
    refs = revisions(os.environ["GITHUB_EVENT_NAME"], payload)
    log = subprocess.check_output(["git", "log", "-z", f"--format={FORMAT}", *refs, "--"],
                                  encoding="utf-8", errors="replace")
    failed = False
    for record in log.split("\0"):
        if record:
            for error in violations(record):
                print(error, file=sys.stderr)
                failed = True
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
