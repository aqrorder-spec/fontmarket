"""DOCS-SYNC-01/-03 selection lanes: workflow applicability + run classification.

Covers AT-011/012/013 (path rules decide which workflows are expected),
AT-023 (UNMAPPED_WORKFLOW) and the consumer self-registration (AT-054 anti-recursion
is enforced by the synchronizer not listing itself in its own trigger — the
registry consumer role is what keeps its own runs out of the unmapped bucket).
"""
import json
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
REPO = os.path.dirname(os.path.dirname(SRC))
sys.path.insert(0, SRC)

import registry as reg  # noqa: E402
import evidence as ev  # noqa: E402

WORKFLOW_REGISTRY = json.load(open(os.path.join(REPO, ".github/audit/workflow-registry.json"), encoding="utf-8"))


class Applicability(unittest.TestCase):
    # WO Phase 5: the Browser Agent Smoke runs on every application change
    # (its lanes see what PHPUnit cannot: rendered pages, real navigation).
    def test_identity_change_expects_ci_and_browser_smoke(self):
        ids = reg.applicable_workflows(["modules/Identity/Controllers/Auth.php"], WORKFLOW_REGISTRY)
        self.assertEqual(sorted(ids), ["browser-agent-smoke", "engineering-ci"])

    def test_browser_smoke_change_expects_ci_and_browser_smoke(self):
        ids = reg.applicable_workflows(["tests/browser-agent/scenarios/buyer.sh"], WORKFLOW_REGISTRY)
        self.assertEqual(sorted(ids), ["browser-agent-smoke", "engineering-ci"])

    def test_docs_change_does_not_fire_browser_smoke(self):
        self.assertEqual(reg.applicable_workflows(["docs/MEMORY.md"], WORKFLOW_REGISTRY), ["engineering-ci"])

    def test_harness_change_expects_ci_and_harn09(self):
        ids = reg.applicable_workflows(["scripts/harness/harn09-compose-proof.sh"], WORKFLOW_REGISTRY)
        self.assertEqual(sorted(ids), ["engineering-ci", "harness-harn09"])

    def test_migration_change_expects_ci_and_schema_matrix(self):
        ids = reg.applicable_workflows(["modules/Catalog/Database/Migrations/0010_x.php"], WORKFLOW_REGISTRY)
        self.assertEqual(sorted(ids), ["browser-agent-smoke", "engineering-ci", "schema-contract-matrix"])

    def test_asset_storage_change_expects_ci_and_local_proof(self):
        ids = reg.applicable_workflows(["modules/Asset/Infrastructure/Adapters/Storage/S3SigV4Adapter.php"], WORKFLOW_REGISTRY)
        self.assertEqual(sorted(ids), ["asset-s3-local-proof", "browser-agent-smoke", "engineering-ci"])

    def test_workflow_yaml_change_fires_that_workflow(self):
        ids = reg.applicable_workflows([".github/workflows/harness-harn09.yml"], WORKFLOW_REGISTRY)
        self.assertIn("harness-harn09", ids)
        ids = reg.applicable_workflows([".github/workflows/schema-contract-matrix.yml"], WORKFLOW_REGISTRY)
        self.assertIn("schema-contract-matrix", ids)

    def test_docs_only_paths_expect_only_ci_detector(self):
        ids = reg.applicable_workflows(["docs/audit/README.md", "README.md", ".github/audit/x.json"], WORKFLOW_REGISTRY)
        self.assertEqual(ids, ["engineering-ci"])  # CI has no path filter; the rest must NOT fire (AT-013/AT-058)

    def test_empty_paths_expect_nothing(self):
        self.assertEqual(reg.applicable_workflows([], WORKFLOW_REGISTRY), [])

    def test_harness_workflow_file_change_fires_harn09_not_schema(self):
        ids = reg.applicable_workflows([".github/workflows/harness-harn09.yml"], WORKFLOW_REGISTRY)
        self.assertNotIn("schema-contract-matrix", ids)


class RunClassification(unittest.TestCase):
    def _run(self, name, sha="a" * 40):
        return {"id": 1, "name": name, "head_sha": sha, "event": "push",
                "status": "completed", "conclusion": "success",
                "head_branch": "main", "run_attempt": 1}

    def test_unregistered_workflow_is_unmapped(self):
        c = reg.classify_run(self._run("Mystery Workflow"), WORKFLOW_REGISTRY)
        self.assertFalse(c["mapped"])
        self.assertEqual(c["role"], "unknown")

    def test_registered_source_maps(self):
        c = reg.classify_run(self._run("CI"), WORKFLOW_REGISTRY)
        self.assertTrue(c["mapped"])
        self.assertEqual(c["workflow_id"], "engineering-ci")
        self.assertEqual(c["role"], "source")

    def test_synchronizer_self_run_is_consumer_never_required(self):
        c = reg.classify_run(self._run("Docs Audit Sync"), WORKFLOW_REGISTRY)
        self.assertTrue(c["mapped"])
        self.assertEqual(c["role"], "consumer")
        self.assertNotIn("docs-audit-sync", reg.applicable_workflows(["app/x.php"], WORKFLOW_REGISTRY))

    def test_run_classification_never_evidence_when_unmapped(self):
        c = reg.classify_run(self._run("Mystery Workflow"), WORKFLOW_REGISTRY)
        self.assertNotEqual(c["role"], "source")


class RunFiltering(unittest.TestCase):
    def test_foreign_sha_runs_are_excluded_with_reason(self):
        runs = [
            {"id": 10, "name": "CI", "head_sha": "b" * 40, "event": "push",
             "status": "completed", "conclusion": "success", "head_branch": "main"},
            {"id": 11, "name": "CI", "head_sha": "a" * 40, "event": "push",
             "status": "completed", "conclusion": "success", "head_branch": "main"},
        ]
        kept, excluded = ev.filter_runs(runs, "a" * 40)
        self.assertEqual([r["id"] for r in kept], [11])
        self.assertEqual(len(excluded), 1)
        self.assertEqual(excluded[0]["reason"], "head_sha_mismatch")

    def test_fork_branch_runs_are_excluded_with_reason(self):
        runs = [{"id": 12, "name": "CI", "head_sha": "a" * 40, "event": "push",
                 "status": "completed", "conclusion": "success", "head_branch": "feature-x"}]
        kept, excluded = ev.filter_runs(runs, "a" * 40)
        self.assertEqual(kept, [])
        self.assertEqual(excluded[0]["reason"], "head_branch_not_default")


if __name__ == "__main__":
    unittest.main()
