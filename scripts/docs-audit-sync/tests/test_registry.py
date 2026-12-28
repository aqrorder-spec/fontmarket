"""Registry validation lanes: workflow path-rule drift, documentation coverage and
missing document targets (AT-005, AT-006, AT-007). Uses fixture workflow YAMLs and
mini registries, plus one live-tree lane against the real repository registries.
"""
import json
import os
import sys
import tempfile
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
REPO = os.path.dirname(os.path.dirname(SRC))
sys.path.insert(0, SRC)
FIX = os.path.join(BASE, "fixtures")

import registry as reg  # noqa: E402

REAL_WF = json.load(open(os.path.join(REPO, ".github/audit/workflow-registry.json"), encoding="utf-8"))
REAL_MAP = json.load(open(os.path.join(REPO, ".github/audit/documentation-map.json"), encoding="utf-8"))


class YamlMetaExtraction(unittest.TestCase):
    def test_extracts_name_and_push_paths(self):
        meta = reg.extract_workflow_yaml_meta(os.path.join(FIX, ".github/workflows/workflow-harn09.yml"))
        self.assertEqual(meta["name"], "Harness HARN-09 (MinIO healthcheck proof)")
        self.assertEqual(meta["push_paths"],
                         ["deploy/local-harness/**", "scripts/harness/**",
                          ".github/workflows/harness-harn09.yml"])
        self.assertTrue(meta["workflow_dispatch"])
        self.assertIsNone(meta["parse_warning"])

    def test_no_paths_means_all_paths(self):
        meta = reg.extract_workflow_yaml_meta(os.path.join(FIX, ".github/workflows/workflow-ci.yml"))
        self.assertEqual(meta["name"], "CI")
        self.assertIsNone(meta["push_paths"])

    def test_unparseable_yaml_records_warning_not_guess(self):
        bad = os.path.join(tempfile.mkdtemp(prefix="das-reg-"), "bad.yml")
        with open(bad, "w", encoding="utf-8") as f:
            f.write("name: X\non: [push]\n")
        meta = reg.extract_workflow_yaml_meta(bad)
        self.assertIsNotNone(meta["parse_warning"])


class WorkflowDrift(unittest.TestCase):
    def _entry(self, name, paths, fname="workflow-harn09.yml"):
        return {"id": "t", "workflow_name": name, "workflow_file": ".github/workflows/" + fname,
                "path_rules": paths, "events": ["push"], "evidence_classes": [],
                "required_for": []}

    def test_matching_registry_has_no_drift(self):
        entry = self._entry("Harness HARN-09 (MinIO healthcheck proof)",
                            ["deploy/local-harness/**", "scripts/harness/**",
                             ".github/workflows/harness-harn09.yml"])
        findings = reg.validate_workflow_registry({"workflows": [entry]}, repo_root=FIX)
        self.assertEqual([f for f in findings if f["type"] == "WORKFLOW_PATH_RULE_DRIFT"], [])

    def test_extra_registry_path_is_drift(self):
        entry = self._entry("Harness HARN-09 (MinIO healthcheck proof)",
                            ["deploy/local-harness/**", "scripts/harness/**",
                             ".github/workflows/harness-harn09.yml", "modules/**"])
        findings = reg.validate_workflow_registry({"workflows": [entry]}, repo_root=FIX)
        self.assertTrue(any(f["type"] == "WORKFLOW_PATH_RULE_DRIFT" for f in findings))

    def test_name_mismatch_is_drift(self):
        entry = self._entry("Wrong Name", ["deploy/local-harness/**", "scripts/harness/**",
                                           ".github/workflows/harness-harn09.yml"])
        findings = reg.validate_workflow_registry({"workflows": [entry]}, repo_root=FIX)
        self.assertTrue(any(f["type"] == "WORKFLOW_NAME_DRIFT" for f in findings))

    def test_missing_workflow_file_is_finding(self):
        entry = self._entry("CI", ["**/*"], fname="does-not-exist.yml")
        findings = reg.validate_workflow_registry({"workflows": [entry]}, repo_root=FIX)
        self.assertTrue(any(f["type"] == "WORKFLOW_FILE_MISSING" for f in findings))

    def test_all_paths_registry_matches_no_filter_yaml(self):
        entry = self._entry("CI", ["**/*"], fname="workflow-ci.yml")
        findings = reg.validate_workflow_registry({"workflows": [entry]}, repo_root=FIX)
        self.assertEqual([f for f in findings if f["type"] == "WORKFLOW_PATH_RULE_DRIFT"], [])

    def test_consumer_entry_is_exempt_from_path_drift(self):
        entry = {"id": "docs-audit-sync", "workflow_name": "Docs Audit Sync",
                 "workflow_file": ".github/workflows/docs-audit-sync.yml",
                 "role": "consumer", "consumer": True, "events": ["workflow_run"],
                 "path_rules": [], "evidence_classes": [], "required_for": []}
        findings = reg.validate_workflow_registry({"workflows": [entry]}, repo_root=FIX)
        self.assertEqual([f for f in findings if "DRIFT" in f["type"]], [])


class DocumentationCoverage(unittest.TestCase):
    MINI_MAP = {
        "documents": [
            {"path": "docs/audit/README.md", "classification": "ACTIVE_AUDIT_DOCUMENT"},
            {"path": "docs/plans/p.md", "classification": "ACTIVE_PLAN"},
        ],
        "glob_rules": [
            {"pattern": "docs/audit/**", "classification": "ACTIVE_AUDIT_DOCUMENT"},
            {"pattern": "docs/plans/**", "classification": "ACTIVE_PLAN"},
            {"pattern": "docs/history/**", "classification": "HISTORICAL_REFERENCE"},
        ],
    }

    def test_every_tracked_file_classified_exactly_once(self):
        tracked = ["docs/audit/README.md", "docs/audit/HARNESS/HARNESS-AUDIT.md",
                   "docs/plans/p.md", "docs/plans/q.md", "docs/history/old.md"]
        cov = reg.coverage(tracked, self.MINI_MAP)
        self.assertEqual(cov["unmapped"], [])
        self.assertEqual(cov["classifications"]["docs/audit/HARNESS/HARNESS-AUDIT.md"],
                         "ACTIVE_AUDIT_DOCUMENT")
        self.assertEqual(cov["classifications"]["docs/plans/q.md"], "ACTIVE_PLAN")

    def test_unmatched_active_audit_doc_is_unmapped_finding(self):
        tracked = ["docs/audit/README.md", "notes/stray.md"]
        cov = reg.coverage(tracked, self.MINI_MAP)
        self.assertEqual(cov["unmapped"], ["notes/stray.md"])

    def test_explicit_entry_wins_over_glob(self):
        cov = reg.coverage(["docs/plans/p.md"], self.MINI_MAP)
        self.assertEqual(cov["classifications"]["docs/plans/p.md"], "ACTIVE_PLAN")

    def test_real_map_classifies_every_real_tracked_coverage_file(self):
        tracked = reg.list_tracked_all(REPO)
        cov = reg.coverage(tracked, REAL_MAP)
        self.assertEqual(cov["unmapped"], [])
        self.assertEqual(cov["duplicate_explicit"], [])

    def test_missing_document_target_is_finding(self):
        fmap = {"documents": [{"path": "docs/audit/GHOST.md",
                               "classification": "ACTIVE_AUDIT_DOCUMENT"}],
                "glob_rules": []}
        findings = reg.validate_document_targets(fmap, ["docs/audit/README.md"])
        self.assertEqual([f["type"] for f in findings], ["MISSING_DOCUMENT_TARGET"])
        self.assertEqual(reg.validate_document_targets(
            {"documents": [{"path": "docs/audit/README.md",
                           "classification": "ACTIVE_AUDIT_DOCUMENT"}]},
            ["docs/audit/README.md"]), [])


class RealWorkflowRegistryDrift(unittest.TestCase):
    def test_real_registry_agrees_with_live_workflow_yaml(self):
        findings = reg.validate_workflow_registry(REAL_WF, repo_root=REPO)
        drift = [f for f in findings if "DRIFT" in f["type"] or f["type"] == "WORKFLOW_FILE_MISSING"]
        self.assertEqual(drift, [], findings)


if __name__ == "__main__":
    unittest.main()
