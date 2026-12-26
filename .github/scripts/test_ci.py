import contextlib
import io
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

import ci


class Routing(unittest.TestCase):
    def test_plan_only_checkout_and_document_pr(self):
        self.assertEqual(ci.select("push", "all", ["plans/spec.md"], []), set())
        self.assertEqual(ci.select("pull_request", "all", ["composer.json"], ["docs/spec.md"]), set())
        self.assertEqual(ci.select("merge_group", "all", ["composer.json"], ["README.md"]), set(ci.LANES))

    def test_shared_or_deleted_code_requires_runtime(self):
        for path in ["packages/core/src/Decide.php", "composer.lock", ".github/workflows/ci.yml"]:
            self.assertEqual(ci.select("pull_request", "all", ["composer.json"], [path]), set(ci.LANES))
        self.assertEqual(ci.select("pull_request", "all", ["README.md"], ["composer.json"]), set(ci.LANES))

    def test_archive_dependency_and_manual_isolation(self):
        self.assertEqual(ci.select("workflow_dispatch", "consumer", ["composer.json"], []), {"archive", "consumer"})
        self.assertEqual(ci.select("workflow_dispatch", "rust", ["composer.json"], []), {"rust"})
        for event, suite, files in [("push", "unit", ["composer.json"]), ("workflow_dispatch", "postgres", []),
                                   ("workflow_dispatch", "typo", ["composer.json"])]:
            with self.subTest(event=event, suite=suite), self.assertRaises(ValueError):
                ci.select(event, suite, files, [])

    def test_missing_artifacts_and_failures_never_pass_gate(self):
        def needs(active):
            flags = {j: str(j in active).lower() for j in ci.LANES}
            rows = {j: {"result": "success" if j in active else "skipped"} for j in ci.LANES}
            return dict(rows, plan={"result": "success", "outputs": flags}, workflow={"result": "success"})
        with contextlib.redirect_stdout(io.StringIO()):
            for jobs in ([], ci.LANES, ["archive", "consumer"]):
                ci.verdict(needs(jobs))
            for job, reason in [("archive", "failure"), ("consumer", "skipped"), ("unit", "cancelled"), ("workflow", "failure")]:
                rows = needs(ci.LANES)
                rows[job]["result"] = reason
                with self.subTest(job=job), self.assertRaises(ValueError):
                    ci.verdict(rows)
            rows = needs([])
            del rows["plan"]["outputs"]["unit"]
            with self.assertRaises(ValueError):
                ci.verdict(rows)

    def test_removing_entire_package_is_not_a_docs_bootstrap(self):
        with tempfile.TemporaryDirectory() as v:
            root = Path(v)
            def git(*args):
                return subprocess.check_output(["git", "-c", "user.name=CI", "-c", "user.email=ci@example.invalid",
                                                *args], cwd=root, text=True).strip()
            git("init", "-q")
            (root / "composer.json").write_text("{}")
            git("add", "composer.json")
            git("commit", "-qm", "old package")
            base = git("rev-parse", "HEAD")
            git("rm", "-q", "composer.json")
            git("commit", "-qm", "remove")
            env = dict(os.environ, EVENT="pull_request", BASE=base, SUITE="all", GITHUB_OUTPUT=str(root / "output"))
            result = subprocess.run(["python3", str(Path(ci.__file__).resolve()), "plan"], cwd=root, env=env,
                                    capture_output=True, text=True)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("Missing package files", result.stderr)
