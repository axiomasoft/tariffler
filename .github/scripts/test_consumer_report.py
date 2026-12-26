import unittest

from consumer_report import PHP_VERSIONS, PROFILES, render


class ConsumerReportTest(unittest.TestCase):
    def setUp(self):
        self.rows = [
            {
                "profile": profile,
                "php": f"{php}.1",
                "composer": "2.8.2",
                "postgres": "16.15",
                "candidate": {"commit": "a" * 40, "index_sha256": "b" * 64},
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

    def test_all_matrix_cells_share_an_identified_candidate(self):
        report = render(self.rows)
        self.assertEqual(report.count("`DecideAccess::decide`"), len(PHP_VERSIONS) * len(PROFILES))
        self.assertIn("core.zip", report)
        self.assertIn("C reserved on meter@2", report)

    def test_missing_profile_is_rejected(self):
        with self.assertRaisesRegex(ValueError, "six profiles"):
            render(self.rows[:-1])

    def test_different_archive_is_rejected(self):
        self.rows[-1]["packages"]["axiomasoft/tariffler"]["sha256"] = "d" * 64
        with self.assertRaisesRegex(ValueError, "Different digests for core.zip"):
            render(self.rows)
