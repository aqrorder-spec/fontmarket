"""DOCS-SYNC-07 report contract lanes: the §12 report contracts, the §16 closeout
wording, disposition vocabulary, schema validation and determinism (AT-050),
and sanitized-only output (AT-034 at the report level).
"""
import json
import os
import sys
import tempfile
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)
SCHEMAS = os.path.join(os.path.dirname(BASE), "schemas")

import compare  # noqa: E402
import evidence as ev  # noqa: E402
import report  # noqa: E402

SHA = "a" * 40
NOW = "2026-12-28T00:00:00Z"

RUN = {"id": 4242, "name": "CI", "event": "push", "status": "completed",
       "conclusion": "success", "head_sha": SHA, "head_branch": "main",
       "run_attempt": 1, "html_url": "https://github.com/aqrorder-spec/fontmarket/actions/runs/4242",
       "path": ".github/workflows/ci.yml"}
JOB = {"id": 9, "name": "tests", "status": "completed", "conclusion": "success",
       "steps": [{"number": 1, "name": "Run tests", "status": "completed",
                  "conclusion": "success"}]}


def build_payload(log_sample=None):
    rec = ev.build_evidence_record(RUN, [JOB], {"workflows": []},
                                   artifacts=[{"id": 88, "name": "migration-gate-evidence",
                                               "size_in_bytes": 12, "expired": False}])
    log_rec = ev.build_log_record(run_id=4242, run_attempt=1, job_id=9, job_name="tests",
                                  state="READ", data=b"OK (2135 tests, 9707 assertions)\n")
    if log_sample:
        log_rec["findings"] = [{"pattern": "bearer_token", "count": 1,
                                "sample": log_sample}]
    ctx = {
        "audit_head_sha": SHA, "code_evidence_sha": SHA, "code_paths": ["app/X.php"],
        "docs_delta": [], "doc_contents": {"docs/PROGRESS.md": "HEAD %s\n" % SHA},
        "workflow_registry": {"workflows": []},
        "evidence": {"runs": [rec], "waiting_for": [], "missing_expected": [],
                     "metrics": {"engineering-ci": {"parser": "ci", "confidence": "LOG_DERIVED",
                                                     "metrics": {"phpunit_tests": 2135,
                                                                 "phpunit_assertions": 9707}}},
                     "ci_tests_job": {"conclusion": "success", "missing_steps": []},
                     "collection_error": None},
        "registry_validation": {"workflow_findings": [], "module_findings": [],
                                 "coverage": {"unmapped": [], "classifications": {},
                                              "duplicate_explicit": []},
                                 "missing_documents": []},
        "module_registry": {"modules": [
            {"id": "01", "name": "Identity", "roots": ["modules/Identity"],
             "repository_status": "PRESENT — CI EVIDENCE", "checklist_focus": "sessions"},
            {"id": "05", "name": "Content / Blog", "roots": [],
             "repository_status": "NO MODULE ROOT FOUND", "checklist_focus": "blog"}]},
        "documentation_map": {"documents": [], "glob_rules": []},
        "tracked_files": ["docs/audit/README.md"],
        "now": NOW,
    }
    comp = compare.run_comparator(ctx)
    return {
        "repository": "aqrorder-spec/fontmarket",
        "audit_head_sha": SHA,
        "code_evidence_sha": SHA,
        "audit_event": "workflow_run",
        "index": {
            "workflow_runs": [rec],
            "jobs": rec["jobs"],
            "steps": [s for j in rec["jobs"] for s in j["steps"]],
            "logs": [log_rec],
            "artifacts": [{"run_id": 4242, "artifact_id": 88, "name": "migration-gate-evidence",
                           "state": "READ", "sha256": "0" * 64, "size_in_bytes": 12,
                           "expired": False, "entries": []}],
            "missing_expected": [],
            "unknown_workflows": [],
            "collection_warnings": [],
        },
        "comparator": comp,
        "registry_validation": ctx["registry_validation"],
        "changed_paths": {"code_paths": ["app/X.php"], "docs_delta": []},
        "log_findings": [log_rec],
        "artifact_inventory": [{"run_id": 4242, "artifact_id": 88,
                                "name": "migration-gate-evidence", "state": "READ"}],
    }


class ReportFiles(unittest.TestCase):
    def setUp(self):
        self.out = tempfile.mkdtemp(prefix="das-report-")
        self.files = report.write_reports(self.out, build_payload(), now=NOW)

    def test_all_required_report_files_written(self):
        names = set(os.listdir(self.out))
        for required in ("ACTIONS-EVIDENCE-INDEX.json", "DOCUMENTATION-CHECKLIST-REPORT.md",
                         "DOCS-UPDATE-PLAN.json", "DOCS-AUDIT-SUMMARY.md",
                         "registry-validation.json", "changed-paths.txt",
                         "log-findings.jsonl", "artifact-inventory.json"):
            self.assertIn(required, names)
        self.assertIn("CHECKLIST-RESULTS.json", names)

    def test_evidence_index_schema_valid(self):
        data = json.load(open(os.path.join(self.out, "ACTIONS-EVIDENCE-INDEX.json")))
        schema = json.load(open(os.path.join(SCHEMAS, "actions-evidence-index.schema.json")))
        errors = report.validate_simple(data, schema)
        self.assertEqual(errors, [])
        for field in ("schema_version", "repository", "audit_head_sha", "code_evidence_sha",
                      "audit_event", "generated_at_utc", "changed_paths_digest",
                      "workflow_runs", "jobs", "steps", "logs", "artifacts",
                      "missing_expected", "unknown_workflows", "collection_warnings"):
            self.assertIn(field, data)

    def test_update_plan_schema_valid(self):
        data = json.load(open(os.path.join(self.out, "DOCS-UPDATE-PLAN.json")))
        schema = json.load(open(os.path.join(SCHEMAS, "docs-update-plan.schema.json")))
        self.assertEqual(report.validate_simple(data, schema), [])
        for item in data["items"]:
            for field in ("rule_id", "document", "finding", "evidence_refs", "status",
                          "severity", "confidence", "action_mode", "owner_approval_required",
                          "proposed_change"):
                self.assertIn(field, item)

    def test_checklist_results_schema_valid(self):
        data = json.load(open(os.path.join(self.out, "CHECKLIST-RESULTS.json")))
        schema = json.load(open(os.path.join(SCHEMAS, "checklist-report.schema.json")))
        self.assertEqual(report.validate_simple(data, schema), [])
        for r in data["results"]:
            self.assertIn(r["status"], report.CHECKLIST_STATUSES)
            self.assertIn(r["severity"], report.SEVERITIES)
            self.assertIn(r["confidence"], report.CONFIDENCES)
            self.assertIn(r["action_mode"], report.ACTION_MODES)
        self.assertIn(data["disposition"], report.DISPOSITIONS)

    def test_checklist_report_has_eleven_required_sections(self):
        text = open(os.path.join(self.out, "DOCUMENTATION-CHECKLIST-REPORT.md")).read()
        for heading in ("Audit head SHA and code evidence SHA",
                        "Source workflow run table",
                        "Collection completeness and log/artifact availability",
                        "Engineering test outcomes and skipped steps",
                        "Module 01–28 checklist table",
                        "Audit pack coverage table",
                        "Update-required documents",
                        "Owner actions and production gaps",
                        "Historical/superseded references",
                        "Warnings, missing runs/artifacts and parser limits",
                        "Disposition"):
            self.assertIn(heading, text, heading)

    def test_summary_has_mandatory_disclaimer_and_dashboard(self):
        text = open(os.path.join(self.out, "DOCS-AUDIT-SUMMARY.md")).read()
        self.assertIn(report.MANDATORY_DISCLAIMER, text)
        self.assertIn(SHA, text)
        self.assertIn("28", text)

    def test_reports_are_deterministic_for_fixed_clock(self):
        out2 = tempfile.mkdtemp(prefix="das-report2-")
        report.write_reports(out2, build_payload(), now=NOW)
        for name in ("ACTIONS-EVIDENCE-INDEX.json", "DOCS-UPDATE-PLAN.json",
                     "DOCUMENTATION-CHECKLIST-REPORT.md", "DOCS-AUDIT-SUMMARY.md",
                     "CHECKLIST-RESULTS.json"):
            a = open(os.path.join(self.out, name)).read()
            b = open(os.path.join(out2, name)).read()
            self.assertEqual(a, b, name)

    def test_planted_secret_never_reaches_reports(self):
        out3 = tempfile.mkdtemp(prefix="das-report3-")
        payload = build_payload(log_sample="Authorization: Bearer tok_ABCDEFGHIJKLMNOP123456")
        report.write_reports(out3, payload, now=NOW)
        for name in os.listdir(out3):
            content = open(os.path.join(out3, name)).read()
            self.assertNotIn("tok_ABCDEFGHIJKLMNOP123456", content, name)

    def test_validate_simple_catches_missing_required(self):
        schema = {"type": "object", "properties": {"a": {"type": "integer"}},
                  "required": ["a"]}
        self.assertEqual(report.validate_simple({"a": 1}, schema), [])
        self.assertNotEqual(report.validate_simple({}, schema), [])
        self.assertNotEqual(report.validate_simple({"a": "x"}, schema), [])


if __name__ == "__main__":
    unittest.main()
