"""DOCS-SYNC-04 job/step normalization lanes: AT-019 (latest attempt only),
AT-020 (skipped job preserved as skipped — never success), and MISSING_STEP
(an expected step absent is never a pass).
"""
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import evidence as ev  # noqa: E402


def job(conclusion="success", name="tests"):
    return {"id": 9, "name": name, "status": "completed", "conclusion": conclusion,
            "started_at": "2026-12-28T10:00:00Z", "completed_at": "2026-12-28T10:05:00Z",
            "runner_name": "runner-1", "steps": [
                {"number": 1, "name": "Set up job", "status": "completed",
                 "conclusion": "success"},
                {"number": 2, "name": "Install dependencies", "status": "completed",
                 "conclusion": "success"},
                {"number": 3, "name": "Run tests", "status": "completed",
                 "conclusion": "success"},
            ]}


class JobNormalization(unittest.TestCase):
    def test_skipped_job_conclusion_is_preserved(self):
        j = ev.normalize_job(job(conclusion="skipped"))
        self.assertEqual(j["conclusion"], "skipped")
        self.assertEqual(ev.normalize_job(job(conclusion="cancelled"))["conclusion"], "cancelled")
        self.assertEqual(ev.normalize_job(job(conclusion="timed_out"))["conclusion"], "timed_out")
        self.assertEqual(ev.normalize_job(job(conclusion="failure"))["conclusion"], "failure")
        self.assertEqual(ev.normalize_job(job(conclusion="neutral"))["conclusion"], "neutral")
        self.assertEqual(ev.normalize_job(job(conclusion="action_required"))["conclusion"], "action_required")

    def test_job_fields_captured(self):
        j = ev.normalize_job(job())
        self.assertEqual(j["job_id"], 9)
        self.assertEqual(j["name"], "tests")
        self.assertEqual(j["started_at"], "2026-12-28T10:00:00Z")
        self.assertEqual(j["runner_name"], "runner-1")
        self.assertEqual(len(j["steps"]), 3)

    def test_step_fields_preserved(self):
        j = ev.normalize_job(job())
        s = j["steps"][0]
        self.assertEqual(s["number"], 1)
        self.assertEqual(s["name"], "Set up job")
        self.assertEqual(s["conclusion"], "success")
        skipped = ev.normalize_job(job())["steps"]
        self.assertEqual(skipped[0]["status"], "completed")

    def test_skipped_step_stays_skipped(self):
        j = job()
        j["steps"][2] = {"number": 3, "name": "Run tests", "status": "completed",
                         "conclusion": "skipped"}
        n = ev.normalize_job(j)
        self.assertEqual(n["steps"][2]["conclusion"], "skipped")


class MissingSteps(unittest.TestCase):
    def test_expected_step_absent_is_missing_step(self):
        j = ev.normalize_job(job())
        missing = ev.missing_expected_steps(j["steps"], ["Run tests", "Frontend build"])
        self.assertEqual(missing, ["Frontend build"])

    def test_all_present_no_missing(self):
        j = ev.normalize_job(job())
        self.assertEqual(ev.missing_expected_steps(j["steps"], ["Run tests"]), [])


class RunNormalization(unittest.TestCase):
    def test_run_provenance_recorded(self):
        wf_registry = {"workflows": [{"id": "engineering-ci", "workflow_name": "CI",
                                      "workflow_file": ".github/workflows/ci.yml",
                                      "events": ["push"], "path_rules": ["**/*"],
                                      "evidence_classes": [], "required_for": []}]}
        run = {"id": 4242, "name": "CI", "event": "push", "status": "completed",
               "conclusion": "success", "head_sha": "a" * 40, "head_branch": "main",
               "run_attempt": 1, "run_number": 7,
               "html_url": "https://github.com/aqrorder-spec/fontmarket/actions/runs/4242",
               "created_at": "2026-12-28T09:00:00Z", "updated_at": "2026-12-28T09:20:00Z",
               "path": ".github/workflows/ci.yml"}
        n = ev.normalize_run(run, wf_registry)
        self.assertEqual(n["run_id"], 4242)
        self.assertEqual(n["run_attempt"], 1)
        self.assertEqual(n["head_sha"], "a" * 40)
        self.assertEqual(n["workflow_name"], "CI")
        self.assertEqual(n["workflow_id"], "engineering-ci")
        self.assertTrue(n["mapped"])
        self.assertIn("jobs_url", n)
        self.assertIn("html_url", n)

    def test_attempt_is_kept_not_merged(self):
        run = {"id": 4242, "name": "CI", "event": "push", "status": "completed",
               "conclusion": "failure", "head_sha": "a" * 40, "head_branch": "main",
               "run_attempt": 3}
        n = ev.normalize_run(run, {"workflows": []})
        self.assertEqual(n["run_attempt"], 3)  # earlier attempts stay history; never merged

    def test_sha256_digest_helper(self):
        self.assertEqual(ev.sha256_hex(b"abc"),
                         "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad")


if __name__ == "__main__":
    unittest.main()
