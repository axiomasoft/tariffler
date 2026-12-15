"""Verify that both CI runtimes tested the same candidate and render their results."""

import json
import sys
from pathlib import Path

PROFILES = ("core", "core+sponsorship", "core+quotas", "runtime-all", "external-meter", "dev-testkit")
PHP_VERSIONS = ("8.4", "8.5", "8.6")


def render(rows):
    cells = {}
    candidates = set()
    digests = {}
    for row in rows:
        php = ".".join(row["php"].split(".")[:2])
        profile = row["profile"]
        if (php, profile) in cells:
            raise ValueError(f"Duplicate matrix cell {php} / {profile}")
        cells[php, profile] = row
        candidates.add((row["candidate"]["commit"], row["candidate"]["index_sha256"]))
        packages = list(row["packages"].values())
        if profile == "external-meter":
            packages.extend(row["result"]["v1_installation"]["packages"].values())
        for package in packages:
            archive, digest = package["archive"], package["sha256"]
            if digests.setdefault(archive, digest) != digest:
                raise ValueError(f"Different digests for {archive}")
    if set(cells) != {(php, profile) for php in PHP_VERSIONS for profile in PROFILES}:
        raise ValueError("Expected all six profiles across all PHP versions")
    if len(candidates) != 1:
        raise ValueError("Expected a single candidate for the entire matrix")
    commit, index_digest = candidates.pop()
    report = [
        "## Tariffler consumer matrix", "",
        f"Source commit `{commit}` · feed SHA-256 `{index_digest}`", "",
        "| Profile | PHP | Composer | PostgreSQL | Installed Tariffler packages | Actual tables | Public call | Result |",
        "| --- | --- | --- | --- | --- | --- | --- | --- |",
    ]
    for php in PHP_VERSIONS:
        for profile in PROFILES:
            row = cells[php, profile]
            result = row["result"]
            packages = "<br>".join(f"`{name}` {pkg['version']}" for name, pkg in row["packages"].items())
            tables = "<br>".join(f"`{table}`" for table in row["tables"])
            if profile == "external-meter":
                verdict = ", ".join(f"{label} on {result[key]['handler']}" for key, label in (
                    ("settle_A", "A settled"), ("correct_A", "A corrected"), ("release_B", "B released"), ("reserve_C", "C reserved"),
                ))
            elif profile == "dev-testkit":
                verdict = f"Fixture evidence checked at {result['testkit_checked_at']}"
            elif "decision" in result:
                verdict = f"{result['decision']['outcome']} / {result['decision']['reason']}"
            elif "self_pay" in result:
                verdict = f"Included / billable / unresolved = {' / '.join(result['self_pay']['split'])}"
            else:
                verdict = result["outcome"]
            report.append(f"| {profile} | {row['php']} | {row['composer']} | {row['postgres']} | {packages} | {tables} | `{result['call']}` | {verdict} |")
    report.extend(["", "| Archive | SHA-256 |", "| --- | --- |"])
    report.extend(f"| `{archive}` | `{digest}` |" for archive, digest in sorted(digests.items()))

    return "\n".join(report)


if __name__ == "__main__":
    rows = [row for path in sys.argv[1:] for row in json.loads(Path(path).read_text())]
    print(render(rows))
