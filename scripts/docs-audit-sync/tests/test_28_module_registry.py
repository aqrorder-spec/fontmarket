"""28-module registry contract lanes (AT-001..AT-004, AT-048): exactly 28 canonical
domains, rootless domains never fabricated, roots refreshed from the live tree.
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

MODULES = json.load(open(os.path.join(REPO, ".github/audit/module-registry.json"), encoding="utf-8"))["modules"]


class Structure(unittest.TestCase):
    def test_exactly_28_unique_ids_01_to_28(self):
        ids = [m["id"] for m in MODULES]
        self.assertEqual(len(ids), 28)
        self.assertEqual(ids, ["%02d" % i for i in range(1, 29)])
        self.assertEqual(len(set(ids)), 28)

    def test_every_module_has_mandatory_fields(self):
        for m in MODULES:
            for field in ("id", "name", "roots", "repository_status", "inventory_source",
                          "evidence_rules", "document_targets", "owner_gate_policy",
                          "checklist_focus"):
                self.assertIn(field, m, (m["id"], field))
            self.assertEqual(m["owner_gate_policy"], "never_close_from_ci_only")
            self.assertTrue(m["document_targets"])
            self.assertTrue(m["evidence_rules"])

    def test_no_duplicate_names(self):
        names = [m["name"] for m in MODULES]
        self.assertEqual(len(set(names)), 28)


class RootlessDomains(unittest.TestCase):
    # D05-BUILD-01 (2027-01-02): Content gained its module root — the
    # rootless set is now SEVEN (resynced in the same push, Lesson 72 —
    # the LiveTreeFreshness lane forces the root rows with the module).
    ROOTLESS = {"09", "12", "20", "21", "22", "24", "26"}

    def test_ten_rootless_domains_have_empty_roots_and_honest_status(self):
        rootless = {m["id"] for m in MODULES if not m["roots"]}
        self.assertEqual(rootless, self.ROOTLESS)
        for m in MODULES:
            if m["id"] in self.ROOTLESS:
                self.assertEqual(m["roots"], [])
                self.assertIn("NO MODULE ROOT FOUND", m["repository_status"])

    def test_rooted_domains_have_single_root(self):
        for m in MODULES:
            if m["id"] not in self.ROOTLESS:
                self.assertEqual(len(m["roots"]), 1)
                self.assertIn("PRESENT", m["repository_status"])


class LiveTreeFreshness(unittest.TestCase):
    def test_roots_exist_on_disk_and_status_says_present(self):
        for m in MODULES:
            for root in m["roots"]:
                self.assertTrue(os.path.isdir(os.path.join(REPO, root)), root)
                self.assertIn("PRESENT", m["repository_status"])

    def _row(self, mid, name, roots, status):
        return {"id": mid, "name": name, "roots": roots, "repository_status": status,
                "inventory_source": "x", "evidence_rules": ["module_source"],
                "document_targets": ["d"], "owner_gate_policy": "never_close_from_ci_only"}

    def test_validator_flags_root_drift_both_directions(self):
        fake = {"modules": [
            self._row("01", "Identity", ["modules/Identity"], "PRESENT — CI EVIDENCE"),
            self._row("02", "Ghost", ["modules/DoesNotExist"], "PRESENT — CI EVIDENCE"),
            self._row("03", "Catalog", [], "NO MODULE ROOT FOUND"),
        ]}
        findings = reg.validate_module_registry(fake, repo_root=REPO)
        types = {f["type"] for f in findings}
        self.assertIn("ROOT_MISSING_ON_DISK", types)       # 02 claims a root that is absent
        self.assertIn("ROOTLESS_BUT_ROOT_EXISTS", types)    # 03 claims rootless; Catalog exists

    def test_real_registry_has_no_root_drift(self):
        findings = reg.validate_module_registry(
            json.load(open(os.path.join(REPO, ".github/audit/module-registry.json"), encoding="utf-8")),
            repo_root=REPO)
        self.assertEqual(findings, [], findings)

    def test_mom_cross_cutting_registered_without_being_a_29th_module(self):
        full = json.load(open(os.path.join(REPO, ".github/audit/module-registry.json"), encoding="utf-8"))
        mom = full["cross_cutting"]["operating_mode"]
        self.assertEqual(mom["checkpoints"], ["MOM-%02d" % i for i in range(0, 9)])
        self.assertEqual(mom["owner_gate_policy"], "never_close_from_ci_only")
        self.assertEqual(len(full["modules"]), 28)


if __name__ == "__main__":
    unittest.main()
