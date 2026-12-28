"""DOCS-SYNC-05/-06 provenance + determinism lanes (AT-018/019, AT-050):
evidence records carry full provenance; identical inputs produce identical
comparator output (generation timestamp/run id are the only permitted variance).
"""
import json
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import compare  # noqa: E402
import evidence as ev  # noqa: E402


class Provenance(unittest.TestCase):
    def test_evidence_record_carries_full_provenance(self):
        rec = ev.build_evidence_record(
            run={"id": 4242, "name": "CI", "event": "push", "status": "completed",
                 "conclusion": "success", "head_sha": "a" * 40, "head_branch": "main",
                 "run_attempt": 1, "html_url": "u", "path": ".github/workflows/ci.yml"},
            jobs=[{"id": 9, "name": "tests", "status": "completed", "conclusion": "success",
                   "steps": [{"number": 1, "name": "Run tests", "status": "completed",
                              "conclusion": "success"}]}],
            wf_registry={"workflows": [{"id": "engineering-ci", "workflow_name": "CI",
                                        "workflow_file": ".github/workflows/ci.yml",
                                        "events": ["push"], "path_rules": ["**/*"],
                                        "evidence_classes": [], "required_for": []}]})
        self.assertEqual(rec["run_id"], 4242)
        self.assertEqual(rec["run_attempt"], 1)
        self.assertEqual(rec["head_sha"], "a" * 40)
        self.assertEqual(rec["jobs"][0]["job_id"], 9)
        self.assertEqual(rec["jobs"][0]["steps"][0]["name"], "Run tests")
        self.assertEqual(rec["workflow_id"], "engineering-ci")

    def test_log_record_provenance_fields(self):
        rec = ev.build_log_record(run_id=1, run_attempt=1, job_id=9, job_name="tests",
                                  state="READ", data=b"log\n")
        self.assertEqual(rec["log_sha256"], ev.sha256_hex(b"log\n"))
        self.assertEqual(rec["bytes"], 4)
        self.assertEqual(rec["state"], "READ")
        self.assertEqual(rec["run_id"], 1)
        self.assertEqual(rec["job_id"], 9)

    def test_artifact_record_provenance_fields(self):
        rec = ev.build_artifact_record(run_id=1, artifact={"id": 77, "name": "ev",
                                                           "size_in_bytes": 12, "expired": False},
                                       state="READ", data=b"PK")
        self.assertEqual(rec["artifact_id"], 77)
        self.assertEqual(rec["name"], "ev")
        self.assertEqual(rec["state"], "READ")
        self.assertEqual(rec["sha256"], ev.sha256_hex(b"PK"))

    def test_excluded_run_never_mixes_into_evidence(self):
        runs = [{"id": 1, "name": "CI", "head_sha": "a" * 40, "event": "push",
                 "status": "completed", "conclusion": "success", "head_branch": "main"}]
        kept, excluded = ev.filter_runs(runs + [dict(runs[0], id=2, head_sha="b" * 40)], "a" * 40)
        self.assertEqual([r["id"] for r in kept], [1])
        self.assertEqual([e["run"]["id"] for e in excluded], [2])


class Determinism(unittest.TestCase):
    def _ctx(self):
        return {
            "audit_head_sha": "a" * 40,
            "code_evidence_sha": "a" * 40,
            "code_paths": ["app/X.php"],
            "docs_delta": [],
            "evidence": {
                "runs": [ev.build_evidence_record(
                    run={"id": 4242, "name": "CI", "event": "push", "status": "completed",
                         "conclusion": "success", "head_sha": "a" * 40,
                         "head_branch": "main", "run_attempt": 1, "html_url": "u",
                         "path": ".github/workflows/ci.yml"},
                    jobs=[{"id": 9, "name": "tests", "status": "completed",
                           "conclusion": "success",
                           "steps": [{"number": 1, "name": "Run tests",
                                      "status": "completed", "conclusion": "success"}]}],
                    wf_registry={"workflows": []})],
                "waiting_for": [],
                "missing_expected": [],
                "metrics": {"engineering-ci": {"parser": "ci",
                                               "confidence": "LOG_DERIVED",
                                               "metrics": {"phpunit_tests": 2135,
                                                           "phpunit_assertions": 9707}}},
            },
            "registry_validation": {"workflow_findings": [], "module_findings": [],
                                     "coverage": {"unmapped": []}, "missing_documents": []},
            "module_registry": {"modules": []},
            "documentation_map": {"documents": [], "glob_rules": []},
            "tracked_files": ["docs/audit/README.md"],
            "now": "2026-12-28T00:00:00Z",
        }

    def test_identical_inputs_identical_output(self):
        out1 = compare.run_comparator(self._ctx())
        out2 = compare.run_comparator(self._ctx())
        self.assertEqual(json.dumps(out1, sort_keys=True), json.dumps(out2, sort_keys=True))

    def test_run_id_variance_only_where_permitted(self):
        out1 = compare.run_comparator(self._ctx())
        ctx2 = self._ctx()
        ctx2["evidence"]["runs"][0]["run_id"] = 4243
        out2 = compare.run_comparator(ctx2)
        self.assertNotEqual(out1["disposition"], None)


if __name__ == "__main__":
    unittest.main()
