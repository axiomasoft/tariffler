"""Summarize PHPUnit Clover XML line coverage and enforce a minimum threshold."""

import argparse
from pathlib import Path
import re
import sys
from xml.etree import ElementTree

PACKAGES = ("core", "quotas", "sponsorship")


def classify(filename):
    normalized = filename.replace("\\", "/")
    match = re.search(r"/packages/(core|quotas|sponsorship)/src/", normalized)
    if match:
        return match.group(1)
    if normalized.startswith(("packages/core/src/", "packages/quotas/src/", "packages/sponsorship/src/")):
        return normalized.split("/", 2)[1]
    return "other"


def summarize(root):
    totals = {pkg: [0, 0] for pkg in PACKAGES}
    other = [0, 0]
    for file_el in root.iter("file"):
        metrics = file_el.find("metrics")
        if metrics is None:
            continue
        statements = int(metrics.attrib.get("statements", "0"))
        covered = int(metrics.attrib.get("coveredstatements", "0"))
        bucket = classify(file_el.attrib.get("name", ""))
        target = totals[bucket] if bucket in totals else other
        target[0] += covered
        target[1] += statements
    total_covered = sum(c for c, _ in totals.values()) + other[0]
    total_statements = sum(s for _, s in totals.values()) + other[1]
    if total_statements <= 0:
        raise ValueError("Clover report contains zero executable statements.")
    rows = []
    for pkg in PACKAGES:
        cov, stmts = totals[pkg]
        pct = (cov / stmts * 100.0) if stmts > 0 else 0.0
        rows.append((pkg, cov, stmts, pct))
    if other[1] > 0:
        rows.append(("other", other[0], other[1], other[0] / other[1] * 100.0))
    overall_pct = total_covered / total_statements * 100.0
    return rows, total_covered, total_statements, overall_pct


def render(root, min_line_coverage=None):
    rows, total_covered, total_statements, overall_pct = summarize(root)
    lines = [
        "## Unit test line coverage (pcov)",
        "",
        "| Package | Covered statements | Total statements | Line coverage |",
        "| --- | ---: | ---: | ---: |",
    ]
    for pkg, cov, stmts, pct in rows:
        lines.append(f"| `{pkg}` | {cov} | {stmts} | {pct:.2f}% |")
    lines.append(f"| **Total** | **{total_covered}** | **{total_statements}** | **{overall_pct:.2f}%** |")
    if min_line_coverage is not None:
        lines.extend(["", f"Minimum threshold: `{min_line_coverage:.2f}%`."])
        if overall_pct < min_line_coverage:
            raise ValueError(
                f"Unit line coverage {overall_pct:.2f}% is below threshold {min_line_coverage:.2f}%."
            )
    return "\n".join(lines)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("clover", type=Path)
    parser.add_argument("--min-line-coverage", type=float, default=None)
    args = parser.parse_args()
    root = ElementTree.parse(args.clover).getroot()
    print(render(root, args.min_line_coverage))


if __name__ == "__main__":
    main()
