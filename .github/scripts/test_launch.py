"""Regression tests for the watcher handoff. Git operations use a disposable repository."""
import argparse
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

LAUNCHER = Path(__file__).resolve().parents[2] / "plans/tariffler/workflows/launch.py"
spec = importlib.util.spec_from_file_location("tariffler_launcher", LAUNCHER)
launcher = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = launcher
spec.loader.exec_module(launcher)


class Handoff(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.repo = Path(temp.name) / "repo"
        self.repo.mkdir()
        self.state = Path(temp.name) / "observer"
        state_patch = patch.object(launcher, "state_root", return_value=self.state)
        state_patch.start()
        self.addCleanup(state_patch.stop)
        self.table = launcher.tasks()
        self.task = self.table["E1.1"]
        def git(*args):
            return subprocess.check_output(["git", "-c", "user.name=Fixture", "-c", "user.email=ci@example.invalid",
                                            *args], cwd=self.repo, text=True).strip()
        self.git = git
        git("init", "-q")
        git("commit", "-q", "--allow-empty", "-m", "base")
        self.base = git("rev-parse", "HEAD")
        self.impl = {"role": "implement", "lane": "primary", "input": "adhoc@123abc", "run": "cnd-s",
                     "log": str(self.state / "conductor/detached/cnd-s.log"), "repo": str(self.repo), "head": self.base}
        git("commit", "-q", "--allow-empty", "-m", "adhoc(adhoc@123abc): E1.1 bootstrap")
        self.head = git("rev-parse", "HEAD")
        step = {"status": "done", "result": {"sha": self.head}}
        launcher.save(self.state / "conductor/cnd-s/state.json", {"items": {"adhoc@123abc": {"steps": {"commit": step}}}})
        self.review = dict(self.impl, input="adhoc@098abc", run="cnd-a", head=self.head, role="review")
        history = {"base": self.base, "launches": [self.impl, self.review]}
        launcher.save(self.state / "runs/E1.1.json", history)
        launcher.save(self.state / "routes/E1.1-primary.json", {"reviewer": "Astra"})
        for entry in (self.impl, self.review):
            folder = launcher.artifacts(self.repo, entry)
            launcher.save(folder / "register.json", {"status": "done"})
            launcher.save(folder / "evidence/V1.json", {"check_id": "V1", "exit": 0,
                          "procedure": {"cmd": self.task.check if entry is self.impl else f"git diff --check {self.base}..{self.head}"}})
        self.proof = {"subject": "TARIFFLER.E1.1", "base": self.base, "candidate": {"head": self.head},
                      "reviewer": {"provider": "codex", "model": "gpt-6.2-astra", "effort": "medium"},
                      "run": "cnd-a", "verdict": "GREEN", "open": {"major": 0, "blocker": 0}}
        self.file = launcher.artifacts(self.repo, self.review) / "review-receipt.json"
        self.args = argparse.Namespace(receipt=str(self.file), base=self.base, ci_run=None)
        # SKM normally stores these outside the product diff.
        (self.repo / ".git/info/exclude").write_text(".swissknifeman/\n")

    def accept(self, ci=None):
        launcher.save(self.file, self.proof)
        native = launcher.cmd
        def call(argv, cwd):
            if argv[:2] == ["orch.py", "validate"]:
                return '{"valid":true}'
            if argv[:3] == ["gh", "run", "view"]:
                return json.dumps(ci)
            return native(argv, cwd)
        with patch.object(launcher, "cmd", side_effect=call):
            launcher.accept(self.args, self.task, self.table, self.repo)

    def test_native_receipt_opens_only_dependency(self):
        with self.assertRaises(ValueError):
            launcher.require_dependencies(self.table["E1.2"], self.table, self.repo)
        self.accept()
        launcher.require_dependencies(self.table["E1.2"], self.table, self.repo)
        with self.assertRaises(ValueError):
            launcher.require_dependencies(self.table["E2.1"], self.table, self.repo)

    def test_rejects_old_sha_and_red_receipt(self):
        self.proof["candidate"]["head"] = self.base
        with self.assertRaises(ValueError):
            self.accept()
        self.proof["candidate"]["head"] = self.head
        self.proof["verdict"] = "RED"
        with self.assertRaises(ValueError):
            self.accept()
        self.assertFalse(launcher.receipt_path(self.task.id).exists())

    def test_accepts_automatic_gate_on_tested_commit(self):
        self.args.ci_run = "71"
        run = {"headSha": self.head, "event": "pull_request", "conclusion": "success", "url": "https://ci.example/71",
               "workflowName": "Tariffler CI", "jobs": [{"name": "Tariffler CI gate", "conclusion": "skipped"}]}
        with self.assertRaises(ValueError):
            self.accept(run)
        run["jobs"][0]["conclusion"] = "success"
        self.accept(run)
        self.assertEqual(launcher.read(launcher.receipt_path(self.task.id))["ci"], run["url"])

    def test_rejects_unregistered_commit_with_matching_title(self):
        subprocess.run(["git", "-c", "user.name=Fixture", "-c", "user.email=ci@example.invalid", "commit", "-q",
                        "--allow-empty", "-m", "adhoc(adhoc@123abc): E1.1 bootstrap"], cwd=self.repo, check=True)
        self.proof["candidate"]["head"] = launcher.revision(self.repo, "HEAD")
        with self.assertRaisesRegex(ValueError, "registered commit"):
            self.accept()

    def test_rejects_targeted_ci_and_failed_native_check(self):
        self.args.ci_run = "71"
        with self.assertRaises(ValueError):
            self.accept({"headSha": self.head, "event": "workflow_dispatch", "conclusion": "success",
                         "url": "test", "workflowName": "Tariffler CI"})
        self.args.ci_run = None
        launcher.save(launcher.artifacts(self.repo, self.impl) / "evidence/V1.json", {"check_id": "V1", "exit": 1})
        with self.assertRaises(ValueError):
            self.accept()

    def test_fresh_clone_continues_published_red_and_preserves_base(self):
        (self.state / "runs/E1.1.json").unlink()
        (self.state / "routes/E1.1-primary.json").unlink()
        (self.repo / "product").write_text("candidate\n")
        self.git("add", "product")
        self.git("commit", "-qm", "reviewed E1.1")
        reviewed = self.git("rev-parse", "HEAD")
        (self.repo / "plan.md").write_text("handoff\n")
        self.git("add", "plan.md")
        self.git("commit", "-qm", "publish handoff")
        tip = self.git("rev-parse", "HEAD")
        root = self.repo.parent / "plan-root"
        plan = root / "plans/tariffler"
        checkpoint = plan / "review/handoff/E1.1.json"
        proof = dict(self.proof, verdict="RED", open={"major": 3, "blocker": 0},
                     candidate={"head": reviewed, "paths": {"product": self.git("rev-parse", reviewed + ":product")}},
                     findings=[{"id": key} for key in ("F1", "F2", "F3")])
        launcher.save(checkpoint, proof)
        args = argparse.Namespace(command="implement", start=True, feedback=None, base=None, extra_grok=False)
        native = launcher.cmd

        def call(argv, cwd):
            if argv[:2] == ["orch.py", "validate"]:
                self.assertEqual(argv[2:], ["review-receipt", str(checkpoint)])
                return '{"valid":true}'
            if argv[:2] == ["orch.py", "conduct"]:
                if "--dry-run" in argv:
                    return json.dumps({"routes": {"executor": {"provider": "codex", "model": launcher.EXECUTOR}},
                                       "available": {"executor": True}, "unavailable": {}})
                return json.dumps({"run_id": "cnd-new", "log": str(self.state / "new.log")})
            return native(argv, cwd)

        with (patch.object(launcher, "ROOT", root), patch.object(launcher, "PLAN", plan),
              patch.object(launcher, "task_brief", return_value="current specification"),
              patch.object(launcher, "write_input", return_value="adhoc@fresh") as draft,
              patch.object(launcher, "cmd", side_effect=call)):
            launcher.do_launch(args, self.task, self.table, self.repo, self.state)
            command = draft.call_args.args[1]
            goal = command[command.index("--goal") + 1]
            for finding in proof["findings"]:
                self.assertIn(finding["id"], goal)
            history = launcher.read(self.state / "runs/E1.1.json")
            self.assertEqual(history["base"], self.base)
            self.assertEqual(history["handoff"]["head"], reviewed)
            self.assertEqual(history["handoff"]["reviewer"], "Astra")
            self.assertEqual(history["launches"][-1]["head"], tip)
            self.assertFalse(launcher.receipt_path("E1.1").exists())
            with self.assertRaises(subprocess.CalledProcessError):
                launcher.check_transferred_candidate(self.repo, checkpoint, history["handoff"], self.base)
            (self.repo / "product").write_text("unreviewed\n")
            self.git("commit", "-qam", "change reviewed code")
            with self.assertRaisesRegex(ValueError, "differ from the merged candidate"):
                launcher.check_transferred_candidate(self.repo, checkpoint, history["handoff"], "HEAD")
