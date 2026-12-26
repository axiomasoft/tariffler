"""Assemble E7.3 evidence from the successful lanes of a single CI run."""

import argparse
import json
import os
import re
import subprocess
from pathlib import Path
from xml.etree import ElementTree

from consumer_report import PHP_VERSIONS, PROFILES, render

ACCESS = r"Tariffler\Tests\Postgres\AccessPostgresTest"
COVERAGE = r"Tariffler\Sponsorship\Tests\Coverage\CoveragePostgresTest"
QUOTAS = r"Tariffler\Quotas\Tests\Postgres\ReservationsPostgresTest"
REPLAY = r"Tariffler\Quotas\Tests\Postgres\QuotaReplayPostgresTest"
RECOVERY = (r"Tariffler\Tests\Postgres\QuotaRecoveryPostgresTest::"
            "test_restored_writer_waits_for_the_remote_frontier_and_replays_without_money_or_ledger_duplicates")
SOURCE_WINDOWS = REPLAY + "::test_source_windows_annual_issuance_and_replacements"
PENDING = "pending_external_dependency"
INSTALLATION_PROOFS = {
    "core": "Core-only discovery and migrations, with the assigned term pinned to v1.",
    "core+sponsorship": "Discovered sponsorship supplies delegated boolean access.",
    "core+quotas": "Direct quota funding, splits, replacements and source windows.",
    "runtime-all": "Combined discovery, mixed funding, shared pool and tranche.",
    "external-meter": "Upgrade v1 to v2 preserves settlement, release and correction on v1 snapshots.",
    "dev-testkit": "Dev-only fixture package provides time-bound authority evidence.",
}

# Consumer results come from the installed packages. PostgreSQL cases also exercise
# scenarios that need more than a single Laravel application or database session.
SCENARIOS = {
    "S1": ("core, dev-testkit", "E1.3/read", (
        ACCESS + "::test_s1_core_only_keeps_v1_and_reads_without_writing",
    ), "Both reads allow on v1 after v2 is published. Reads leave the command journal unchanged.", ""),
    "S2": ("core+sponsorship", "E2.2/parent-revoked", (
        COVERAGE + "::test_s2_a_subject_revocation_preserves_the_other_adult_and_authorized_history",
    ), "Two children resolve to the same home basis. Revocation denies the affected actor and protects history.",
        f"`{PENDING}` · Edufy E6.2/E6.3 covers host authority, the family pool and dispatch after revocation."),
    "S3": ("runtime-all", "E3.5/rebuild", (
        REPLAY + "::test_shared_and_tranche_use_one_writer_from_two_tenant_databases",
    ), "Two tenants share one central writer. Sublimits isolate schools and a replayed tranche transfers stock once.",
        f"`{PENDING}` · Edufy E6.3 covers host tenant routing."),
    "S4": ("core+quotas, runtime-all", "E2.3/self-pay, E3.5/core-quotas", (
        COVERAGE + "::test_s4_school_self_pay_short_circuits_a_higher_priority_sponsor",
        COVERAGE + "::test_mixed_funding_explains_candidates_only_to_an_authorized_viewer",
        QUOTAS + "::test_different_pools_serialize_on_the_shared_consent_window",
    ), "Self-pay takes precedence. Mixed coverage preserves the two bases and the school payer. The cap serializes across pools.",
        "Paid-route proofs and billing accounts are fixtures."),
    "S5": ("core+sponsorship", "E2.3/cardinality", (
        COVERAGE + "::test_s5_missing_context_is_unresolved_at_every_assignment_cardinality",
    ), "Missing context always gives unresolved/context_required. Explicit context selects the route.", ""),
    "S6": ("core+quotas, runtime-all", "E3.2/reserve-split, E3.2/all-or-nothing", (
        QUOTAS + "::test_route_version_mismatch_does_not_consume_any_part_of_a_paid_request",
    ), "A and B use 800 + 200 included. B exports one line for 300. An unqualified route refuses the entire reserve.",
        f"`{PENDING}` · Billium E5.4 must admit the paid token and prove the 60 kopeck charge on M1."),
    "S7": ("core+quotas, runtime-all", "E3.3/replace-450, E3.3/replace-150, E3.3/resolve-excess", (
        QUOTAS + "::test_usage_replaces_the_full_split_on_the_original_funding",
    ), "Replacement keeps the original basis. Quantity 450 exports 250 on M1, 150 exports zero, 540 leaves 40 unresolved.",
        f"`{PENDING}` · Billium E5.4 must preserve the original invoice and issue one −10 kopeck credit on M1 with zero charge on M2."),
    "S8": ("core+quotas, runtime-all", "E4.1/inclusive-cache, E4.1/no-final", (SOURCE_WINDOWS,),
        "500 ordinary + 100 cached + 200 output gives 800 per attempt. Redelivery is idempotent and missing final evidence holds the reserve.",
        f"`{PENDING}` · Edufy E6.3 covers live provider receipts and COGS integration."),
    "S9": ("core+quotas, runtime-all", "E4.3/annual", (SOURCE_WINDOWS,),
        "Twelve unique monthly grants. The boundary changes availability from 100 to 120 and keeps prior policy history.", ""),
    "S10": ("second/fixed, core+quotas, runtime-all", "E4.3/two-acts, E4.3/unaccepted-report", (SOURCE_WINDOWS,),
        "The lesson exports 2,700 second once. The fixed act records a separate occurrence and neither act debits the school pool.",
        f"`{PENDING}` · Edufy/Billium E5.2 covers fixed line ownership and end-to-end freeze, rating, booking, document and correction."),
    "S11": ("core+quotas, runtime-all", "E4.2/last-seat, E4.2/three-levels, E4.2/missing-baseline", (
        QUOTAS + "::test_meters_two_processes_compete_for_the_last_seat_and_release_one_ownership",
        QUOTAS + "::test_meters_gauge_integrates_15_30_5_gib_and_refuses_a_gap",
        QUOTAS + "::test_meters_gauge_revises_only_affected_facts_and_reseals_with_original_attribution",
    ), "One contender wins the last seat. Release frees it. Gauge average/peak/latest are 15/30/5 GiB and gaps prevent sealing.", ""),
    "S12": ("core+quotas, runtime-all", "E3.4/gap, E3.4/ack-missing, E7.2/remote-ahead", (
        ACCESS + "::test_concurrent_journal_key_waits_and_only_the_winner_writes",
        QUOTAS + "::test_delivery_s12_repairs_the_input_resumes_the_cursor_and_reseals_the_old_window",
        RECOVERY,
    ), "Unknown holds and gaps block sealing. A repair reopens delivery. Restore refuses a divergent frontier before writer enable and replay adds no effects.",
        "E7.2 uses a separate PostgreSQL receiver with synthetic money rows."),
}
REQUIRED_CASES = {case for _, _, cases, _, _ in SCENARIOS.values() for case in cases}
EXTERNAL_WAVES = {
    "E6.1": "Host inventory, positions and legacy gaps",
    "E6.2": "Shadow and row parity at one watermark",
    "E6.3": "Reversible rights and new pools, pinned operation owner",
    "E6.4": "Legacy credit transfer and owner approval",
    "E6.5": "Money shadow, E5.2 adapter qualification and E5.4 for token",
    "E6.6": "Stop, drain and rollback rehearsal against host SLA",
    "E6.7": "Declared boundary of reversibility",
    "E6.8": "Reverse transfer with pending outcomes and lost ACK",
}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def clean_head():
    require(not subprocess.check_output(["git", "status", "--porcelain"]), "Candidate worktree must be clean")
    commit = subprocess.check_output(["git", "rev-parse", "--verify", "HEAD"], text=True).strip()
    require(os.environ.get("GITHUB_SHA", commit) == commit, "Candidate HEAD differs from the CI checkout")
    return commit


def digest(value):
    require(re.fullmatch(r"[0-9a-f]{64}", value), "Expected a SHA-256 digest")
    return value


def portable(content):
    require(not re.search(r"/(?:home|Users)/|[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}", content),
            "Evidence contains a local path or an email address")
    return content


def recovery_receipt(report):
    backup, frontier = report["backup_position"], report["frontier"]
    before = report["before_backup_and_after_restore"]
    replayed = report["primary_and_restored_after_replay"]
    require((backup["out_through"], backup["input_through"], frontier["common_through"], frontier["input_through"]) ==
            ("10", "12", "11", "13"), "Unexpected recovery frontier")
    refusals = report["pre_writer_refusals"]
    require(refusals == ["remote_ahead", "remote_position_gap", "digest_mismatch", "key_mismatch"],
            "Missing recovery refusal while writer was closed")
    require(report["delivery_replays"] == {"writer_closed": 11, "writer_open": 11}
            and report["remote_effects_before_and_after_replay"] == [11, 11]
            and report["duplicate_money_rows"] == report["remote_new_effects"] == 0,
            "Recovery replay changed the remote effects")
    require(before["outbox_rows"] == 10 and replayed["outbox_rows"] == 11 and replayed["movements"] > 0
            and before["projection_differences"] == replayed["projection_differences"] == [],
            "Missing recovery ledger or outbox comparison")
    return {
        "backup_position": {"out_through": backup["out_through"], "input_through": backup["input_through"],
                            "archive_sha256": digest(backup["archive_sha256"])},
        "frontier": {"common_through": frontier["common_through"], "input_through": frontier["input_through"],
                     "archive_sha256": digest(frontier["archive_sha256"])},
        "pre_writer_refusals": refusals,
        "delivery_replays": report["delivery_replays"],
        "remote_effects_before_and_after_replay": report["remote_effects_before_and_after_replay"],
        "duplicate_money_rows": report["duplicate_money_rows"],
        "remote_new_effects": report["remote_new_effects"],
        "primary_and_restored_after_replay": {key: replayed[key] for key in ("movements", "outbox_rows")}
        | {"movement_digest": digest(replayed["movement_digest"])},
    }


def capture_postgres(commit, ci_run, junit, recovery):
    green = set()
    for case in junit.iter("testcase"):
        name = case.attrib["name"].split(" with data set ", 1)[0]
        test = case.attrib["class"] + "::" + name
        if test in REQUIRED_CASES:
            require(len(case) == 0 and int(case.attrib["assertions"]) > 0, f"PostgreSQL case lacks a passing result: {test}")
            green.add(test)
    missing = REQUIRED_CASES - green
    require(not missing, f"Missing PostgreSQL cases: {', '.join(sorted(missing))}")
    return {"commit": commit, "ci_run": ci_run, "passing_cases": sorted(green), "E7.2/remote-ahead": recovery_receipt(recovery)}


def assemble(commit, dist_sha256, rows, postgres, ci_run):
    require(re.fullmatch(r"[0-9a-f]{40}(?:[0-9a-f]{24})?", commit), "Expected the candidate commit SHA")
    require(re.fullmatch(r"[0-9]+", ci_run), "Expected a CI run ID")
    candidate = {"commit": commit, "index_sha256": digest(dist_sha256)}
    require(all(row["candidate"] == candidate for row in rows),
            "E7.1 consumer matrix must match HEAD and the archived dist_sha256")
    require(postgres["commit"] == commit, "E7.2 and PostgreSQL evidence must match HEAD")
    require(postgres["ci_run"] == ci_run, "E7.2 and PostgreSQL evidence must come from the candidate CI run")
    require(set(postgres["passing_cases"]) == REQUIRED_CASES, "Incomplete PostgreSQL evidence")
    matrix = render(rows)
    recovery = postgres["E7.2/remote-ahead"]
    replay = recovery["primary_and_restored_after_replay"]

    php_list = ", ".join(PHP_VERSIONS)
    artifact_list = ", ".join(f"`tariffler-consumer-php-{v}`" for v in PHP_VERSIONS)
    report = [
        "# Tariffler E7.3 release candidate", "",
        f"Tariffler commit `{commit}` · CI run `{ci_run}` · E7.1 dist_sha256 `{dist_sha256}`", "",
        "CI passed `composer ci:test`, `composer ci:postgres`, `composer ci:build-dist` and `composer ci:consumer`.",
        f"The [E7.1 installation matrix](consumer-matrix.md) tested the same archive on PHP {php_list}.",
        "The [PostgreSQL receipt](postgres-evidence.json) records the matching case results and restore/replay audit.", "",
        "Primary Astra review requires this exact commit. The release owner decides on publication, tags and visibility after review. "
        "Each Edufy wave has its own switch owner.", "",
        "## Profile decisions · E7.3/partial-release", "",
        "| Profile | Readiness | Scope or owner condition |", "| --- | --- | --- |",
    ]
    report.extend(f"| {profile} | `eligible` | {INSTALLATION_PROOFS[profile]} |" for profile in PROFILES)
    report.extend([
        "| second/fixed | `eligible` | Tariffler package side. Edufy/Billium qualify the financial adapter through E5.2. |",
        f"| paid token | `{PENDING}` | E5.4 paid-unit contract and pilot qualification by the financial owners. |",
        *(f"| Edufy {wave} | `{PENDING}` | {condition}. Edufy owns the live switch. |"
          for wave, condition in EXTERNAL_WAVES.items()), "",
        "## S1–S12", "",
        "The commit above applies to every row. PostgreSQL case names select the fixtures from that commit. "
        "Quotas installation evidence comes from `composer ci:consumer` (core+quotas and runtime-all). "
        f"The {artifact_list} artifact(s) retain the full fixture results.", "",
        "| Scenario | Profiles | Examples | Command and artifact | Required outcome | Observed result | Boundary |",
        "| --- | --- | --- | --- | --- | --- | --- |",
    ])
    for scenario, (profiles, examples, cases, expected, boundary) in SCENARIOS.items():
        tests = "<br>".join(f"`{case.split('::')[1]}`" for case in cases)
        evidence = f"`composer ci:postgres` · [receipt](postgres-evidence.json)<br>{tests}"
        if scenario in {"S1", "S3", "S4", "S6", "S7", "S8", "S9", "S10", "S11", "S12"}:
            evidence += "<br>`composer ci:consumer` · [matrix](consumer-matrix.md)"
        observed = "Passed the listed local checks."
        if scenario == "S12":
            observed = f"Replay preserved {replay['movements']} movements and {replay['outbox_rows']} outbox rows, with zero duplicate money rows."
        report.append(f"| {scenario} | {profiles} | {examples} | {evidence} | {expected} | {observed} | {boundary} |")
    return portable("\n".join(report) + "\n"), portable(matrix + "\n")


def read_json(path):
    return json.loads(path.read_text(encoding="utf-8"))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    capture = commands.add_parser("capture-postgres")
    for name in ("junit", "recovery", "output"):
        capture.add_argument(name, type=Path)
    candidate = commands.add_parser("assemble")
    candidate.add_argument("dist_sha256")
    candidate.add_argument("postgres", type=Path)
    candidate.add_argument("output", type=Path)
    candidate.add_argument("consumer", type=Path, nargs="+")
    args = parser.parse_args()
    commit = clean_head()
    ci_run = os.environ["GITHUB_RUN_ID"]
    if args.command == "capture-postgres":
        evidence = capture_postgres(commit, ci_run, ElementTree.parse(args.junit).getroot(), read_json(args.recovery))
        args.output.write_text(portable(json.dumps(evidence, indent=2) + "\n"), encoding="utf-8")
    else:
        postgres = read_json(args.postgres)
        rows = [row for path in args.consumer for row in read_json(path)]
        report, matrix = assemble(commit, args.dist_sha256, rows, postgres, ci_run)
        receipt = portable(json.dumps(postgres, indent=2) + "\n")
        args.output.mkdir()
        for name, content in (("candidate.md", report), ("consumer-matrix.md", matrix), ("postgres-evidence.json", receipt)):
            (args.output / name).write_text(content, encoding="utf-8")


if __name__ == "__main__":
    main()
