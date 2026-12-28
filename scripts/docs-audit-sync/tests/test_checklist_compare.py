"""DOCS-SYNC-06 comparator lanes: deterministic, evidence-backed checklist results
and document update items. Covers AT-036..AT-052 (status honesty, stale refs,
owner-gate preservation, determinism, registry-incompleteness).
"""
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import compare  # noqa: E402
import evidence as ev  # noqa: E402

SHA = "a" * 40
OTHER_SHA = "b" * 40

CI_RUN = {"id": 4242, "name": "CI", "event": "push", "status": "completed",
          "conclusion": "success", "head_sha": SHA, "head_branch": "main",
          "run_attempt": 1, "html_url": "u", "path": ".github/workflows/ci.yml"}
CI_JOB = {"id": 9, "name": "tests", "status": "completed", "conclusion": "success",
          "steps": [{"number": 1, "name": "Run tests", "status": "completed",
                     "conclusion": "success"}]}
HARN_RUN = {"id": 4243, "name": "Harness HARN-09 (MinIO healthcheck proof)",
            "event": "push", "status": "completed", "conclusion": "success",
            "head_sha": SHA, "head_branch": "main", "run_attempt": 1,
            "html_url": "u2", "path": ".github/workflows/harness-harn09.yml"}
WF_REGISTRY = {"workflows": [
    {"id": "engineering-ci", "workflow_name": "CI", "workflow_file": ".github/workflows/ci.yml",
     "events": ["push"], "path_rules": ["**/*"], "required_for": [],
     "evidence_classes": ["phpunit", "migration_gate"]},
    {"id": "harness-harn09", "workflow_name": "Harness HARN-09 (MinIO healthcheck proof)",
     "workflow_file": ".github/workflows/harness-harn09.yml", "events": ["push"],
     "path_rules": ["scripts/harness/**"], "required_for": [],
     "evidence_classes": ["harn09_hardening", "harn09_artifact"]},
]}

PROGRESS_CURRENT = "## 2026-12-28 DOCS-AUDIT-SYNC batch\n\nHEAD %s closed with CI run 4242.\n" % SHA
PROGRESS_STALE = "## old wave\n\nHEAD %s closed with CI run 4242.\n" % OTHER_SHA
README_CURRENT = "Baseline: `main @ %s`\n" % SHA
README_STALE = "Baseline: `main @ %s`\n" % OTHER_SHA
README_NO_SHA = "Welcome to the marketplace.\n"
SDD_OPEN = "DEC-0042: single vs multi seller mode — OPEN (owner decision, never CI-closable)\n"
OVC_OPEN = "Section D production verification: PV-01 real payment capture — OPEN (owner-side)\n"
HARNESS_AUDIT_HONEST = "HARN-09: static contract PASS; runtime matrix remains OPEN/BLOCKED (registry access, HARN-10).\n"
HARNESS_AUDIT_CLOSED = "HARN-09: runtime matrix CLOSED and complete.\n"
MEV = ("module,tier,ci_run\n"
       "Identity,VERIFIED-CI,4242\n"
       "Catalog,VERIFIED-CI,\n"
       "Engagement,VERIFIED-CI,51044926139\n")


def base_ctx():
    return {
        "audit_head_sha": SHA,
        "code_evidence_sha": SHA,
        "code_paths": ["app/X.php"],
        "docs_delta": [],
        "doc_contents": {},
        "workflow_registry": WF_REGISTRY,
        "evidence": {
            "runs": [ev.build_evidence_record(CI_RUN, [CI_JOB], WF_REGISTRY,
                                              artifacts=[{"id": 88, "name": "migration-gate-evidence"}])],
            "waiting_for": [],
            "missing_expected": [],
            "metrics": {"engineering-ci": {"parser": "ci", "confidence": "LOG_DERIVED",
                                          "metrics": {"phpunit_tests": 2135,
                                                      "phpunit_assertions": 9707,
                                                      "composer_audit_advisories": 0}}},
            "ci_tests_job": {"conclusion": "success", "missing_steps": []},
            "collection_error": None,
        },
        "registry_validation": {"workflow_findings": [], "module_findings": [],
                                 "coverage": {"unmapped": [], "classifications": {},
                                              "duplicate_explicit": []},
                                 "missing_documents": []},
        "module_registry": {"modules": [
            {"id": "01", "name": "Identity", "roots": ["modules/Identity"],
             "repository_status": "PRESENT — CI EVIDENCE", "document_targets": [],
             "owner_gate_policy": "never_close_from_ci_only"},
            {"id": "05", "name": "Content / Blog", "roots": [],
             "repository_status": "NO MODULE ROOT FOUND", "document_targets": [],
             "owner_gate_policy": "never_close_from_ci_only"},
        ]},
        "documentation_map": {"documents": [], "glob_rules": []},
        "tracked_files": ["docs/audit/README.md", "README.md", "docs/PROGRESS.md"],
        "now": "2026-12-28T00:00:00Z",
    }


def _result(ctx, rule_id):
    out = compare.run_comparator(ctx)
    for r in out["results"]:
        if r["rule_id"] == rule_id:
            return r
    raise AssertionError("rule not found: %s in %s" % (rule_id, [r["rule_id"] for r in out["results"]]))


class WorkflowCoverage(unittest.TestCase):
    def test_all_expected_present_and_terminal_is_current(self):
        out = compare.run_comparator(base_ctx())
        self.assertEqual(out["disposition"], "IN_SYNC")
        self.assertEqual(_result(base_ctx(), "workflow-run-coverage")["status"], "CURRENT")

    def test_non_terminal_expected_workflow_is_waiting(self):
        ctx = base_ctx()
        ctx["evidence"]["waiting_for"] = ["harness-harn09"]
        out = compare.run_comparator(ctx)
        self.assertEqual(out["disposition"], "WAITING_FOR_EVIDENCE")
        self.assertEqual(_result(ctx, "workflow-run-coverage")["status"],
                         "WAITING_FOR_EVIDENCE")

    def test_applicable_but_absent_workflow_is_missing_expected_run(self):
        ctx = base_ctx()
        ctx["evidence"]["missing_expected"] = ["schema-contract-matrix"]
        self.assertEqual(_result(ctx, "workflow-run-coverage")["status"], "MISSING_EXPECTED_RUN")
        self.assertEqual(compare.run_comparator(ctx)["disposition"], "WAITING_FOR_EVIDENCE")

    def test_collection_error_is_blocked_collection(self):
        ctx = base_ctx()
        ctx["evidence"]["collection_error"] = {"category": "RATE_LIMITED", "status": 403}
        self.assertEqual(compare.run_comparator(ctx)["disposition"], "BLOCKED_COLLECTION")

    def test_registry_drift_is_registry_incomplete(self):
        ctx = base_ctx()
        ctx["registry_validation"]["workflow_findings"] = [
            {"type": "WORKFLOW_PATH_RULE_DRIFT", "workflow": "harness-harn09"}]
        self.assertEqual(compare.run_comparator(ctx)["disposition"], "REGISTRY_INCOMPLETE")
        self.assertEqual(_result(ctx, "workflow-path-drift")["status"], "WORKFLOW_PATH_RULE_DRIFT")


class StatusHonesty(unittest.TestCase):
    def test_ci_tests_job_skipped_is_not_verified_ci(self):
        ctx = base_ctx()
        ctx["evidence"]["ci_tests_job"] = {"conclusion": "skipped", "missing_steps": []}
        r = _result(ctx, "ci-execution-tier")
        self.assertEqual(r["status"], "BLOCKED")
        self.assertIn("VERIFIED-CI", r["explanation"])
        self.assertEqual(compare.run_comparator(ctx)["disposition"], "UPDATES_REQUIRED")

    def test_expected_step_absent_is_missing_step_never_pass(self):
        ctx = base_ctx()
        ctx["evidence"]["ci_tests_job"] = {"conclusion": "success", "missing_steps": ["Run tests"]}
        self.assertEqual(_result(ctx, "ci-execution-tier")["status"], "BLOCKED")

    def test_schema_parity_failure_is_update_required(self):
        ctx = base_ctx()
        ctx["evidence"]["metrics"]["schema-contract-matrix"] = {
            "parser": "schema_contract", "confidence": "LOG_DERIVED",
            "metrics": {"mysql_contract": "PASS", "mariadb_contract": "FAIL",
                        "parity": "FAIL"}}
        r = _result(ctx, "schema-parity-evidence")
        self.assertEqual(r["status"], "UPDATE_REQUIRED")

    def test_harness_static_only_runtime_blocked_with_honest_audit_is_current(self):
        ctx = base_ctx()
        ctx["evidence"]["runs"].append(ev.build_evidence_record(HARN_RUN, [], WF_REGISTRY))
        ctx["evidence"]["metrics"]["harness-harn09"] = {
            "parser": "harness_harn09", "confidence": "LOG_DERIVED",
            "metrics": {"static": "PASS", "registry_access": "denied",
                        "matrix_state": "BLOCKED", "release_gate": "OPEN",
                        "disposition": "STATIC_ONLY_RUNTIME_BLOCKED",
                        "h11_classifier": "FIXED-CI"}}
        ctx["doc_contents"]["docs/audit/HARNESS/HARNESS-AUDIT.md"] = HARNESS_AUDIT_HONEST
        r = _result(ctx, "harness-runtime-status")
        self.assertEqual(r["status"], "CURRENT")
        self.assertIn("STATIC_ONLY_RUNTIME_BLOCKED", r["explanation"])

    def test_harness_audit_claiming_closed_is_p0_owner_decision(self):
        ctx = base_ctx()
        ctx["evidence"]["metrics"]["harness-harn09"] = {
            "parser": "harness_harn09", "confidence": "LOG_DERIVED",
            "metrics": {"static": "PASS", "registry_access": "denied",
                        "matrix_state": "BLOCKED", "release_gate": "OPEN",
                        "disposition": "STATIC_ONLY_RUNTIME_BLOCKED"}}
        ctx["doc_contents"]["docs/audit/HARNESS/HARNESS-AUDIT.md"] = HARNESS_AUDIT_CLOSED
        r = _result(ctx, "harness-runtime-status")
        self.assertEqual(r["status"], "UPDATE_REQUIRED")
        self.assertEqual(r["severity"], "P0")
        self.assertEqual(r["action_mode"], "OWNER_DECISION")
        item = [i for i in compare.run_comparator(ctx)["update_items"]
                if i["rule_id"] == "harness-runtime-status"][0]
        self.assertTrue(item["owner_approval_required"])

    def test_composer_audit_advisories_are_owner_triage_not_job_failure(self):
        ctx = base_ctx()
        ctx["evidence"]["metrics"]["engineering-ci"]["metrics"]["composer_audit_advisories"] = 2
        r = _result(ctx, "composer-audit-record-only")
        self.assertEqual(r["status"], "OWNER_ACTION_REQUIRED")
        self.assertEqual(r["action_mode"], "OWNER_DECISION")
        self.assertIn("record-only", r["explanation"])

    def test_missing_harn09_artifact_is_missing_expected_artifact(self):
        ctx = base_ctx()
        ctx["evidence"]["runs"].append(ev.build_evidence_record(HARN_RUN, [], WF_REGISTRY))
        r = _result(ctx, "artifact-availability")
        self.assertEqual(r["status"], "MISSING_EXPECTED_ARTIFACT")


class DocumentComparison(unittest.TestCase):
    def test_progress_missing_code_evidence_is_update_required_append_only(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/PROGRESS.md"] = PROGRESS_STALE
        r = _result(ctx, "progress-latest")
        self.assertEqual(r["status"], "UPDATE_REQUIRED")
        item = [i for i in compare.run_comparator(ctx)["update_items"]
                if i["rule_id"] == "progress-latest"][0]
        self.assertEqual(item["action_mode"], "APPEND_ONLY")
        self.assertEqual(item["document"], "docs/PROGRESS.md")

    def test_progress_citing_code_evidence_is_current(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/PROGRESS.md"] = PROGRESS_CURRENT
        self.assertEqual(_result(ctx, "progress-latest")["status"], "CURRENT")

    def test_readme_baseline_lifecycle(self):
        ctx = base_ctx()
        ctx["doc_contents"]["README.md"] = README_STALE
        self.assertEqual(_result(ctx, "readme-baseline")["status"], "UPDATE_REQUIRED")
        ctx["doc_contents"]["README.md"] = README_CURRENT
        self.assertEqual(_result(ctx, "readme-baseline")["status"], "CURRENT")
        ctx["doc_contents"]["README.md"] = README_NO_SHA
        self.assertEqual(_result(ctx, "readme-baseline")["status"], "NOT_APPLICABLE")

    def test_ledger_secret_hygiene_finds_planted_token(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/PROGRESS.md"] = "note: token ghp_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA leaked\n"
        r = _result(ctx, "ledger-secret-hygiene")
        self.assertEqual(r["status"], "OWNER_ACTION_REQUIRED")
        self.assertEqual(r["action_mode"], "MANUAL_REVIEW")
        self.assertEqual(r["confidence"], "HEURISTIC_REVIEW")
        self.assertNotIn("ghp_", r["explanation"])

    def test_module_evidence_run_refs(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/audit/implementation/MODULE-EVIDENCE.csv"] = MEV
        r = _result(ctx, "module-evidence-ci-run-refs")
        self.assertEqual(r["status"], "UPDATE_REQUIRED")
        items = [i for i in compare.run_comparator(ctx)["update_items"]
                 if i["rule_id"] == "module-evidence-ci-run-refs"]
        by_row = {i.get("current_value"): i for i in items}
        self.assertEqual(by_row[""]["finding"].split(":")[0], "VERIFIED-CI row without ci_run")  # Catalog row
        self.assertEqual(by_row["51044926139"]["action_mode"], "APPEND_ONLY")  # historical ref preserved

    def test_unmapped_audit_document_is_registry_incomplete(self):
        ctx = base_ctx()
        ctx["registry_validation"]["coverage"]["unmapped"] = ["docs/audit/NEW-PACK.md"]
        self.assertEqual(_result(ctx, "audit-document-coverage")["status"], "UNMAPPED_AUDIT_DOCUMENT")
        self.assertEqual(compare.run_comparator(ctx)["disposition"], "REGISTRY_INCOMPLETE")

    def test_missing_document_target_finding(self):
        ctx = base_ctx()
        ctx["registry_validation"]["missing_documents"] = [
            {"type": "MISSING_DOCUMENT_TARGET", "path": "docs/audit/GHOST.md"}]
        self.assertEqual(_result(ctx, "registry-document-targets")["status"], "MISSING_DOCUMENT_TARGET")


class OwnerGatePreservation(unittest.TestCase):
    def test_owner_decisions_stay_open_regardless_of_green_ci(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/SDD_LEDGER.md"] = SDD_OPEN
        r = _result(ctx, "owner-gates-open")
        self.assertEqual(r["status"], "OWNER_ACTION_REQUIRED")
        self.assertEqual(r["action_mode"], "OWNER_DECISION")
        item = [i for i in compare.run_comparator(ctx)["update_items"]
                if i["rule_id"] == "owner-gates-open"][0]
        self.assertTrue(item["owner_approval_required"])

    def test_production_verification_rows_stay_owner_side(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/audit/OWNER-VERIFICATION-CHECKLIST.md"] = OVC_OPEN
        self.assertEqual(_result(ctx, "production-verification-open")["status"],
                         "OWNER_ACTION_REQUIRED")

    def test_no_factual_refresh_ever_proposed_on_owner_policy_documents(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/SDD_LEDGER.md"] = "stale SHA %s\n" % OTHER_SHA + SDD_OPEN
        ctx["doc_contents"]["docs/audit/OWNER-VERIFICATION-CHECKLIST.md"] = OVC_OPEN
        ctx["doc_contents"]["docs/audit/MODULE-RELEASE-GATES.md"] = "G1 production sign-off OPEN\n"
        out = compare.run_comparator(ctx)
        for item in out["update_items"]:
            if item["document"] in compare.OWNER_POLICY_DOCUMENTS:
                self.assertIn(item["action_mode"], ("MANUAL_REVIEW", "OWNER_DECISION"),
                              (item["document"], item["action_mode"]))

    def test_rootless_domains_never_inferred_implemented(self):
        ctx = base_ctx()
        r = _result(ctx, "module-registry-roots")
        self.assertEqual(r["status"], "CURRENT")
        ctx["module_registry"]["modules"][1]["roots"] = ["modules/Content"]
        ctx["module_registry"]["modules"][1]["repository_status"] = "PRESENT — CI EVIDENCE"
        ctx["registry_validation"]["module_findings"] = [
            {"type": "ROOTLESS_BUT_ROOT_EXISTS", "module": "05"}]
        self.assertEqual(_result(ctx, "module-registry-roots")["status"], "UPDATE_REQUIRED")


class Determinism(unittest.TestCase):
    def test_identical_ctx_identical_results(self):
        ctx = base_ctx()
        ctx["doc_contents"]["docs/PROGRESS.md"] = PROGRESS_STALE
        out1 = compare.run_comparator(ctx)
        out2 = compare.run_comparator(base_ctx())
        out2 = compare.run_comparator(dict(base_ctx(), doc_contents={"docs/PROGRESS.md": PROGRESS_STALE}))
        self.assertEqual([r["rule_id"] for r in out1["results"]],
                         [r["rule_id"] for r in out2["results"]])


if __name__ == "__main__":
    unittest.main()
