"""Select and verify the jobs of one GitHub Actions run."""
import json
import os
from pathlib import Path
import subprocess
import sys

LANES = ("quality", "rust", "unit", "postgres", "archive", "consumer")
PRODUCT_DIRS = {"packages", "tests", "examples", "resources", "src", "database"}
MANIFESTS = {"composer.json", "composer.lock"}


def git(*args):
    return subprocess.check_output(["git", *args])


def product_path(name):
    return name in MANIFESTS or name.partition("/")[0] in PRODUCT_DIRS or name.endswith(".php")


def document_path(name):
    return name.startswith(("docs/", "plans/")) or name.endswith((".md", ".txt")) or name == "LICENSE"


def select(event, suite, head_paths, changed):
    if suite not in ("all", "quality", "rust", "unit", "postgres", "consumer"):
        raise ValueError(f"Unknown suite: {suite}")
    runtime = any(map(product_path, head_paths)) or any(map(product_path, changed))
    if suite != "all":
        if event != "workflow_dispatch" or not runtime:
            raise ValueError(f"{suite} requires a manual dispatch and package sources")
        return {"archive", "consumer"} if suite == "consumer" else {suite}
    docs_only = bool(changed) and all(document_path(p) and not product_path(p) for p in changed)
    if runtime and (event != "pull_request" or not docs_only):
        return set(LANES)
    return set()


def plan():
    event = os.environ["EVENT"]
    base = os.environ.get("BASE", "")
    head = git("ls-tree", "-rz", "--name-only", "HEAD").decode().split("\0")
    changed = []
    if base and base.strip("0"):
        changed = git("diff", "--no-renames", "--name-only", "-z", base, "HEAD").decode().strip("\0").split("\0")
    elif event in ("pull_request", "merge_group"):
        raise ValueError("Missing base SHA")
    lanes = select(event, os.environ.get("SUITE") or "all", head, changed)
    if lanes:
        required = {"composer.json", "composer.lock", "packages/core/composer.json"}
        missing = required - set(head)
        if missing:
            raise ValueError("Missing package files: " + ", ".join(sorted(missing)))
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as out:
        for lane in LANES:
            print(f"{lane}={str(lane in lanes).lower()}", file=out)


def verdict(needs):
    expected = {"plan", "workflow", *LANES}
    if set(needs) != expected:
        raise ValueError("Workflow jobs differ from CI contract")
    flags = needs["plan"].get("outputs", {})
    problems = []
    for job in sorted(expected):
        state = needs[job]["result"]
        if job in LANES and flags.get(job) not in ("true", "false"):
            problems.append(f"{job}: missing plan")
        wanted = "skipped" if job in LANES and flags.get(job) == "false" else "success"
        print(f"{job}: {state} (expected {wanted})")
        if state != wanted:
            problems.append(f"{job}: {state}")
    if problems:
        raise ValueError(", ".join(problems))


if __name__ == "__main__":
    if sys.argv[1:] == ["plan"]:
        plan()
    elif sys.argv[1:] == ["verdict"]:
        verdict(json.loads(os.environ["NEEDS"]))
    else:
        sys.exit("Usage: ci.py plan|verdict")
