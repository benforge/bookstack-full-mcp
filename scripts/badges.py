"""Calculate the README badges from JSON measurements. A null badge has an empty SVG."""
import json
import re
import sys

RESOLUTIONS = ("locked", "lowest", "latest")
INSIGHTS = {"quality": "Code quality", "simplicity": "Code simplicity",
            "architecture": "Architecture", "style": "Code style"}
INVALID = (KeyError, IndexError, ValueError, TypeError)


def ratio(counts):
    passed, total = counts
    if type(passed) is not int or type(total) is not int or not 0 <= passed <= total or not total:
        raise ValueError("Invalid counts")
    return passed * 10000 // total


def percent(label, score, strict=False):
    green = score >= (10000 if strict else 9000)
    color = "green" if green else "orange" if not strict and score >= 8000 else "red"
    return [label, f"{score // 100}.{score % 100:02d}%", color]


def failure(label, message="failed"):
    return [label, message, "red"]


def pooled(data, resolution, batches):
    passed = total = 0
    for batch in batches:
        counts = data["mutation"][resolution][batch["name"]]
        ratio(counts)
        passed += counts[0]
        total += counts[1]
    return ratio([passed, total])


def mutations(data):
    security = "Security mutation score"
    project = "Mutation score"
    try:
        if not 0 <= data["age"] <= 36 * 3600:
            raise ValueError("Stale run")
        batches = data["batches"]
        protected = [b for b in batches if b["domain"] in ("rights", "oauth")]
        score = min(pooled(data, r, protected) for r in RESOLUTIONS)
        complete = set(data["files"]) <= {path for b in batches for path in b["files"]}
        overall = pooled(data, "locked", batches) if complete else 0
        return {
            "security": percent(security, score, True) if overall < 9000 else None,
            "mutation": percent(project, overall) if overall >= 8000 else None,
        }
    except INVALID:
        return {"security": failure(security, "no result"), "mutation": failure(project, "no result")}


def route_badge(data, checks):
    label = f'BookStack {data["inventory"]["version"]} API'
    routes = set(data["inventory"]["routes"])
    tested = set()
    for line in data["routes"].splitlines():
        cells = [cell.strip() for cell in line.strip("| ").split("|")]
        if len(cells) == 7 and re.fullmatch(r"`[a-zA-Z]+Test\.php: .+`", cells[-1]):
            tested.add(cells[0].strip("`"))
    count = len(routes & tested)
    message = f"{count} / {len(routes)} routes tested"
    if any(c.get("tests") is False for c in checks):
        return failure(label)
    if count != len(routes) or not routes:
        return [label, message, "red"]
    if not all(c.get("tests") is True for c in checks):
        return failure(label)
    return [label, message, "green"]


def calculate(data):
    checks = [data["checks"].get(r) or {} for r in RESOLUTIONS]
    badges = {}
    label = "Test coverage"
    try:
        badges["coverage"] = percent(label, min(ratio(c["coverage"]) for c in checks), True)
    except INVALID:
        badges["coverage"] = failure(label, "no result")
    if not all(c.get("tests") is True for c in checks):
        badges["coverage"] = failure(label)
    badges.update(mutations(data))
    badges["routes"] = route_badge(data, checks)
    label = "Official MCP tests"
    passed = data["profiles"] and all(data["conformance"].get(p) is True for p in data["profiles"])
    badges["mcp"] = [label, "passed", "green"] if passed else failure(label)
    level = re.search(r"^\s*level:\s*(\d+)\s*$", data["phpstan"], re.M)
    badges["phpstan"] = (["PHPStan", f"level {level[1]}", "green"]
                         if level and all(c.get("phpstan") is True for c in checks) else failure("PHPStan"))
    for index, (key, label) in enumerate(INSIGHTS.items()):
        try:
            badges[key] = percent(label, min(ratio(c["insights"][index]) for c in checks))
        except INVALID:
            badges[key] = failure(label, "no result")
    return badges


if __name__ == "__main__":
    json.dump(calculate(json.load(sys.stdin)), sys.stdout)
