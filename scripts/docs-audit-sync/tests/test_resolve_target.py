"""DOCS-SYNC-07 trust lanes for resolve-target: AT-015 (manual dispatch validates
the exact supplied SHA; no source workflow rerun), AT-053 (fork/PR workflow_run
events are rejected as trusted main evidence).
"""
import json
import os
import subprocess
import sys
import tempfile
import unittest
import shutil

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)
FIX = os.path.join(BASE, "fixtures")

import sync  # noqa: E402


def git(args, cwd):
    return subprocess.run(["git"] + args, cwd=cwd, check=True,
                          capture_output=True, text=True).stdout


class RepoFixture(unittest.TestCase):
    def setUp(self):
        self.cwd = tempfile.mkdtemp(prefix="das-rt-")
        git(["init", "-q", "-b", "main"], self.cwd)
        git(["config", "user.email", "t@example.invalid"], self.cwd)
        git(["config", "user.name", "t"], self.cwd)
        open(os.path.join(self.cwd, "app.php"), "w").write("<?php\n")
        git(["add", "-A"], self.cwd)
        git(["commit", "-q", "-m", "code"], self.cwd)
        self.code_sha = git(["rev-parse", "HEAD"], self.cwd).strip()
        os.makedirs(os.path.join(self.cwd, "docs"), exist_ok=True)
        open(os.path.join(self.cwd, "docs", "notes.md"), "w").write("d\n")
        git(["add", "-A"], self.cwd)
        git(["commit", "-q", "-m", "docs"], self.cwd)
        self.docs_sha = git(["rev-parse", "HEAD"], self.cwd).strip()
        git(["branch", "side"], self.cwd)
        git(["checkout", "-q", "side"], self.cwd)
        open(os.path.join(self.cwd, "side.php"), "w").write("<?php\n")
        git(["add", "-A"], self.cwd)
        git(["commit", "-q", "-m", "side"], self.cwd)
        self.side_sha = git(["rev-parse", "HEAD"], self.cwd).strip()
        git(["checkout", "-q", "main"], self.cwd)

    def tearDown(self):
        shutil.rmtree(self.cwd, ignore_errors=True)

    def _event(self, name):
        return os.path.join(FIX, name)


class WorkflowRunTrust(RepoFixture):
    def test_push_main_same_repo_resolves(self):
        ev = json.load(open(self._event("event-workflow-run-push.json")))
        ev["workflow_run"]["head_sha"] = self.docs_sha
        path = os.path.join(self.cwd, "ev.json")
        json.dump(ev, open(path, "w"))
        out = sync.resolve_target(path, "", "aqrorder-spec/fontmarket", cwd=self.cwd)
        self.assertEqual(out["audit_head_sha"], self.docs_sha)
        self.assertEqual(out["code_evidence_sha"], self.code_sha)
        self.assertEqual(out["code_short_sha"], self.code_sha[:12])
        self.assertEqual(out["audit_event"], "workflow_run")

    def test_fork_run_rejected(self):
        with self.assertRaises(sync.TargetError):
            sync.resolve_target(self._event("event-workflow-run-fork.json"), "",
                                 "aqrorder-spec/fontmarket", cwd=self.cwd)

    def test_pr_source_event_rejected(self):
        with self.assertRaises(sync.TargetError):
            sync.resolve_target(self._event("event-workflow-run-pr.json"), "",
                                "aqrorder-spec/fontmarket", cwd=self.cwd)

    def test_non_main_branch_rejected(self):
        with self.assertRaises(sync.TargetError):
            sync.resolve_target(self._event("event-workflow-run-branch-not-main.json"), "",
                                "aqrorder-spec/fontmarket", cwd=self.cwd)

    def test_foreign_repository_rejected(self):
        ev = json.load(open(self._event("event-workflow-run-push.json")))
        ev["repository"]["full_name"] = "someone-else/otherrepo"
        path = os.path.join(self.cwd, "ev.json")
        json.dump(ev, open(path, "w"))
        with self.assertRaises(sync.TargetError):
            sync.resolve_target(path, "", "aqrorder-spec/fontmarket", cwd=self.cwd)


class DispatchTrust(RepoFixture):
    def test_dispatch_head_sha_must_be_ancestor_of_main(self):
        with self.assertRaises(sync.TargetError):
            sync.resolve_target(self._event("event-dispatch.json"), self.side_sha,
                                "aqrorder-spec/fontmarket", cwd=self.cwd)

    def test_dispatch_ancestor_sha_accepted(self):
        out = sync.resolve_target(self._event("event-dispatch.json"), self.code_sha,
                                   "aqrorder-spec/fontmarket", cwd=self.cwd)
        self.assertEqual(out["audit_head_sha"], self.code_sha)
        self.assertEqual(out["code_evidence_sha"], self.code_sha)
        self.assertEqual(out["audit_event"], "workflow_dispatch")

    def test_dispatch_without_input_uses_git_head(self):
        out = sync.resolve_target(self._event("event-dispatch.json"), "",
                                   "aqrorder-spec/fontmarket", cwd=self.cwd)
        self.assertEqual(out["audit_head_sha"], self.docs_sha)
        self.assertEqual(out["code_evidence_sha"], self.code_sha)

    def test_github_output_lines_written(self):
        path = os.path.join(self.cwd, "out.txt")
        out = sync.resolve_target(self._event("event-dispatch.json"), self.code_sha,
                                  "aqrorder-spec/fontmarket", cwd=self.cwd,
                                  output_path=path)
        content = open(path).read()
        self.assertIn("audit_head_sha=%s" % self.code_sha, content)
        self.assertIn("code_evidence_sha=%s" % self.code_sha, content)
        self.assertIn("code_short_sha=%s" % self.code_sha[:12], content)


if __name__ == "__main__":
    unittest.main()
