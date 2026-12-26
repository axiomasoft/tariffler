import re
import unittest
from xml.etree import ElementTree

from coverage_report import render, summarize


def make_clover(entries):
    coverage = ElementTree.Element("coverage")
    project = ElementTree.SubElement(coverage, "project")
    for path, covered, statements in entries:
        file_el = ElementTree.SubElement(project, "file", {"name": path})
        ElementTree.SubElement(
            file_el,
            "metrics",
            {"coveredstatements": str(covered), "statements": str(statements)},
        )
    return coverage


class CoverageReportTest(unittest.TestCase):
    def test_groups_packages_and_renders_portable_markdown(self):
        clover = make_clover([
            ("/home/runner/work/tariffler/tariffler/packages/core/src/A.php", 30, 50),
            ("/home/runner/work/tariffler/tariffler/packages/quotas/src/B.php", 20, 40),
            ("packages/sponsorship/src/C.php", 5, 10),
        ])
        rows, cov, stmts, pct = summarize(clover)
        self.assertEqual((cov, stmts), (55, 100))
        self.assertAlmostEqual(pct, 55.0)
        self.assertEqual([r[0] for r in rows], ["core", "quotas", "sponsorship"])
        md = render(clover, min_line_coverage=50.0)
        self.assertIn("**55.00%**", md)
        self.assertNotRegex(md, r"/(?:home|Users)/|[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}")

    def test_rejects_coverage_below_threshold(self):
        clover = make_clover([("packages/core/src/A.php", 2, 10)])
        with self.assertRaisesRegex(ValueError, "below threshold 30.00%"):
            render(clover, min_line_coverage=30.0)

    def test_rejects_empty_report(self):
        clover = make_clover([])
        with self.assertRaisesRegex(ValueError, "zero executable statements"):
            summarize(clover)
