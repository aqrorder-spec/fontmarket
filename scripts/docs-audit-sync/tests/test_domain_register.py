"""The 28-domain implementation register gate (WO Phase 0, Task 0.2): the committed register is
valid, and every rule the work order names is enforced on a mutated copy (exactly 28 rows, enums,
a real module_root, an explicit decision behind every deferral, no COMPLETE claim, one denominator
with the synchronizer's machine registry).
"""
import csv
import os
import sys
import tempfile
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
REPO = os.path.dirname(os.path.dirname(SRC))
sys.path.insert(0, SRC)

import domain_register as dr  # noqa: E402

REGISTER = os.path.join(REPO, "docs", "audit", "28-DOMAIN-IMPLEMENTATION-REGISTER.csv")


def read_rows():
    with open(REGISTER, encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        return list(reader.fieldnames), list(reader)


def mutated(mutate):
    """Writes a mutated copy of the register to a temp file; returns its path."""
    fields, rows = read_rows()
    rows = mutate(rows)
    fd, path = tempfile.mkstemp(suffix=".csv")
    with os.fdopen(fd, "w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)
    return path


def one(rows, **changes):
    out = [dict(r) for r in rows]
    out[0].update(changes)
    return out


class CommittedRegister(unittest.TestCase):
    def test_valid_and_exactly_28_rows_with_20_roots(self):
        # D06-BUILD-01 (2027-01-02): Localization gained its module root —
        # the 19th standalone root (resynced in the same push, Lesson 72).
        self.assertEqual(dr.validate(REGISTER, REPO), [])
        _, rows = read_rows()
        self.assertEqual(len(rows), 28)
        self.assertEqual(sum(1 for r in rows if r["module_root"]), 21)  # D05-BUILD-01: 21 roots (Content joins)
        self.assertEqual([r["domain_id"] for r in rows], ["D%02d" % i for i in range(1, 29)])

    def test_status_dimensions_stay_separate_never_a_complete_claim(self):
        _, rows = read_rows()
        for r in rows:
            for col in dr.STATUS_COLUMNS:
                self.assertNotIn("COMPLETE", r[col].upper(), (r["domain_id"], col))
            if r["module_root"]:
                self.assertTrue(os.path.isdir(os.path.join(REPO, r["module_root"])), r["module_root"])


class Mutations(unittest.TestCase):
    def setUp(self):
        self.temp = []

    def tearDown(self):
        for p in self.temp:
            os.unlink(p)

    def assertViolation(self, mutate, needle):
        path = mutated(mutate)
        self.temp.append(path)
        errors = dr.validate(path, REPO)
        self.assertTrue(any(needle in e for e in errors), (needle, errors))

    def test_27_rows_is_rejected(self):
        self.assertViolation(lambda rows: rows[:-1], "expected exactly 28 rows")

    def test_a_bad_enum_is_rejected(self):
        self.assertViolation(lambda rows: one(rows, scope_status="DONE"), "not one of")

    def test_a_fake_module_root_is_rejected(self):
        self.assertViolation(lambda rows: one(rows, module_root="modules/DoesNotExist"), "is not a directory")

    def test_a_rootless_row_may_not_claim_implemented(self):
        self.assertViolation(lambda rows: one(rows, implementation_status="NO_ROOT"), "NO_ROOT must not name")

    def test_a_deferral_needs_an_owner_decision_reference(self):
        def defer(rows):
            out = [dict(r) for r in rows]
            out[4].update(scope_status="POST_MVP", scope_record="because we feel like it")
            return out
        self.assertViolation(defer, "must reference an owner decision")

    def test_a_complete_status_is_rejected(self):
        self.assertViolation(lambda rows: one(rows, implementation_status="COMPLETE"), "not one of")

    def test_a_name_drift_against_the_machine_registry_is_rejected(self):
        self.assertViolation(lambda rows: one(rows, domain_name="IdentitY"), "differs from the registry")

    def test_an_evidenced_row_needs_an_exact_sha(self):
        self.assertViolation(lambda rows: one(rows, evidence_sha="latest"), "requires an exact evidence_sha")

    def test_a_row_not_citing_the_versioned_ssot_is_rejected(self):
        self.assertViolation(lambda rows: one(rows, architecture_source="somewhere else"), "must cite the versioned SSOT")

    def test_a_duplicate_id_is_rejected(self):
        def dup(rows):
            out = [dict(r) for r in rows]
            out[1]["domain_id"] = out[0]["domain_id"]
            return out
        self.assertViolation(dup, "duplicate domain_id")


if __name__ == "__main__":
    unittest.main()
