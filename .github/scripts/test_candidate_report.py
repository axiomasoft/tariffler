import unittest
from unittest.mock import patch
from xml.etree import ElementTree

from candidate_report import (
    PENDING, RECOVERY, REQUIRED_CASES, SCENARIOS, assemble, capture_postgres, clean_head,
)
from consumer_report import PHP_VERSIONS, PROFILES


class CandidateReportTest(unittest.TestCase):
    def setUp(self):
        self.head = "a" * 40
        self.dist = "b" * 64
        self.run_id = "123"
        self.junit = ElementTree.Element("testsuites")
        for test in sorted(REQUIRED_CASES):
            group, name = test.split("::")
            ElementTree.SubElement(self.junit, "testcase", {"class": group, "name": name, "assertions": "5"})
        self.recovery = {
            "backup_position": {"out_through": "10", "input_through": "12", "archive_sha256": "d" * 64},
            "frontier": {"common_through": "11", "input_through": "13", "archive_sha256": "e" * 64},
            "pre_writer_refusals": ["remote_ahead", "remote_position_gap", "digest_mismatch", "key_mismatch"],
            "delivery_replays": {"writer_closed": 11, "writer_open": 11},
            "remote_effects_before_and_after_replay": [11, 11], "duplicate_money_rows": 0, "remote_new_effects": 0,
            "before_backup_and_after_restore": {"outbox_rows": 10, "projection_differences": []},
            "primary_and_restored_after_replay": {
                "movements": 29, "outbox_rows": 11, "projection_differences": [], "movement_digest": "f" * 64,
            },
        }
        self.rows = [
            {
                "profile": profile, "php": f"{php}.1", "composer": "2.8.2", "postgres": "16.15",
                "candidate": {"commit": self.head, "index_sha256": self.dist},
                "packages": {"axiomasoft/tariffler": {"version": "0.1.0", "archive": "core.zip", "sha256": "c" * 64}},
                "tables": ["trf_spaces"],
                "result": {
                    "call": "DecideAccess::decide", "outcome": "allow", "v1_installation": {"packages": {}},
                    "settle_A": {"handler": "meter@1"}, "correct_A": {"handler": "meter@1"},
                    "release_B": {"handler": "meter@1"}, "reserve_C": {"handler": "meter@2"},
                    "testkit_checked_at": "2026-12-01T00:00:00+00:00",
                },
            }
            for php in PHP_VERSIONS for profile in PROFILES
        ]
        self.postgres = capture_postgres(self.head, self.run_id, self.junit, self.recovery)

    def assemble(self):
        return assemble(self.head, self.dist, self.rows, self.postgres, self.run_id)

    def test_partial_release_lists_twelve_scenarios_and_independent_readiness(self):
        report, matrix = self.assemble()
        self.assertEqual(tuple(SCENARIOS), tuple(f"S{index}" for index in range(1, 13)))
        self.assertEqual(sum(line.startswith("| S") and line[3].isdigit() for line in report.splitlines()), 12)
        for profile in (*PROFILES, "second/fixed"):
            self.assertEqual(report.count(f"| {profile} | `eligible` |"), 1)
        self.assertEqual(report.count(f"| paid token | `{PENDING}` |"), 1)
        self.assertEqual(sum(line.startswith("| Edufy E6.") for line in report.splitlines()), 8)
        self.assertIn("29 movements and 11 outbox rows", report)
        self.assertIn(self.head, matrix)

    def test_a_new_head_cannot_reuse_a_complete_old_consumer_matrix(self):
        self.head = "0" * 40
        with self.assertRaisesRegex(ValueError, "consumer matrix must match HEAD"):
            self.assemble()

    def test_consumer_feed_digest_must_match_the_archived_feed(self):
        self.dist = "0" * 64
        with self.assertRaisesRegex(ValueError, "archived dist_sha256"):
            self.assemble()

    def test_stale_recovery_is_rejected_even_with_a_fresh_consumer_matrix(self):
        for key, old in (("commit", "0" * 40), ("ci_run", "456")):
            with self.subTest(key=key), patch.dict(self.postgres, {key: old}):
                with self.assertRaisesRegex(ValueError, "E7.2 and PostgreSQL evidence must"):
                    self.assemble()

    def test_missing_or_skipped_postgres_case_cannot_count_as_evidence(self):
        recovery = next(case for case in self.junit if case.attrib["name"] == RECOVERY.split("::")[1])
        ElementTree.SubElement(recovery, "skipped")
        with self.assertRaisesRegex(ValueError, "lacks a passing result"):
            capture_postgres(self.head, self.run_id, self.junit, self.recovery)
        self.junit.remove(recovery)
        with self.assertRaisesRegex(ValueError, "Missing PostgreSQL cases"):
            capture_postgres(self.head, self.run_id, self.junit, self.recovery)

    def test_duplicate_payment_invalidates_recovery_receipt(self):
        self.recovery["duplicate_money_rows"] = 1
        with self.assertRaisesRegex(ValueError, "changed the remote effects"):
            capture_postgres(self.head, self.run_id, self.junit, self.recovery)

    def test_reports_reject_local_paths_and_email_addresses(self):
        for value in ("/home/user/feed", "/Users/user/feed", "fixture@example.org"):
            with self.subTest(value=value):
                self.rows[0]["result"]["call"] = value
                with self.assertRaisesRegex(ValueError, "local path or an email address"):
                    self.assemble()

    def test_dirty_checkout_is_rejected_before_identifying_head(self):
        with patch("candidate_report.subprocess.check_output", return_value=b"?? local.txt\n") as git:
            with self.assertRaisesRegex(ValueError, "worktree must be clean"):
                clean_head()
            git.assert_called_once_with(["git", "status", "--porcelain"])
