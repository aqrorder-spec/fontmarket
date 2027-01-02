"""The Phase 2 decision-packet gate: the committed packet is complete and
open (every rule the work order's Phase 2 gating demands), and each rule is
enforced on a mutated copy — the ten scope rows mirror the register, the 26
policy rows are exactly the discovery reports' proposed ids, every source
citation is real, and NO verdict may be pre-filled while a row is OPEN.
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

import decision_packet as dp  # noqa: E402

PACKET = os.path.join(REPO, "docs", "audit", "PHASE2-SCOPE-DECISION-PACKET.csv")


def read_rows():
    with open(PACKET, encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        return list(reader.fieldnames), list(reader)


def write_rows(rows, fields=None):
    fields = fields or dp.COLUMNS
    fd, path = tempfile.mkstemp(suffix=".csv")
    with os.fdopen(fd, "w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)
    return path


class CommittedPacket(unittest.TestCase):
    def test_valid_complete_and_ratification_state_current(self):
        errors = dp.validate(PACKET, REPO)
        self.assertEqual(errors, [])
        fields, rows = read_rows()
        self.assertEqual(fields, dp.COLUMNS)
        # DEC-RAT-01 (2027-01-02): five policy rows RATIFIED-BY-DELEGATION
        # (the owner's directive recorded in each verdict cell). SCOPE-D06,
        # SCOPE-D17 and SCOPE-D05 were each RATIFIED-BY-DIALOG and EXITED
        # the packet when their domains gained module roots (D06/D17
        # closures + the D05 code push — the validator's coverage
        # contract: scope rows cover exactly the register's still-no-root
        # domains; the register notes + the plan doc preserve the
        # MVP_REQUIRED records). The packet is 33 rows: the five DECs +
        # 28 blanks. The lane pins BOTH halves so a future silent change
        # in either direction fails here.
        self.assertEqual(len(rows), 33)
        self.assertEqual(sum(1 for r in rows if r["decision_type"] == "scope_decision"), 7)
        self.assertEqual(sum(1 for r in rows if r["decision_type"] == "policy_decision"), 26)
        ratified = [r for r in rows if r["status"] == "RATIFIED"]
        self.assertEqual(
            sorted(r["item_id"] for r in ratified),
            ["DEC-020", "DEC-022", "DEC-023", "DEC-026", "DEC-027"],
        )
        for r in ratified:
            self.assertEqual(r["decision_type"], "policy_decision")
            self.assertIn("DELEGATED (owner directive 2027-01-02", r["owner_verdict"])
            self.assertEqual(r["verdict_date"], "2027-01-02")
        for r in rows:
            if r["status"] == "OPEN":
                self.assertEqual(r["owner_verdict"], "")
                self.assertEqual(r["verdict_date"], "")

    def test_the_26_ids_are_the_first_hand_count(self):
        _, rows = read_rows()
        ids = sorted(r["item_id"] for r in rows if r["decision_type"] == "policy_decision")
        self.assertEqual(ids, ["DEC-%03d" % n for n in
                               list(range(20, 28)) + list(range(31, 49))])
        self.assertNotIn("DEC-028", ids)
        self.assertNotIn("DEC-030", ids)


class RulesEnforced(unittest.TestCase):
    def mutated_validate(self, mutate):
        _, rows = read_rows()
        path = write_rows(mutate([dict(r) for r in rows]))
        return dp.validate(path, REPO)

    def test_dropped_policy_id_rejected(self):
        errors = self.mutated_validate(lambda rows: rows[:-1])
        self.assertTrue(any("missing" in e and "DEC-048" in e for e in errors))

    def test_invented_policy_id_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["decision_type"] == "policy_decision")
            row["item_id"] = "DEC-099"
            row["source"] = "docs/audit/DOMAIN-DISCOVERY/DOMAIN-DISCOVERY-CONTENT.md"
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("extra" in e and "DEC-099" in e for e in errors))
        self.assertTrue(any("does not cite the id" in e for e in errors))

    def test_dropped_scope_row_rejected(self):
        def bad(rows):
            rows = [r for r in rows if r["item_id"] != "SCOPE-D09"]
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("SCOPE-D09" in e and "missing" in e for e in errors))

    def test_pre_filled_verdict_rejected(self):
        def bad(rows):
            # mutate a still-OPEN scope row (the committed packet carries
            # RATIFIED rows since DEC-RAT-01/D05-BUILD-01 — the first
            # scope_decision row may already hold its verdict)
            row = next(r for r in rows if r["decision_type"] == "scope_decision" and r["status"] == "OPEN")
            row["owner_verdict"] = "MVP_REQUIRED"
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("an agent may never close an owner gate" in e for e in errors))

    def test_ratified_without_date_rejected(self):
        def bad(rows):
            # mutate a row that is still OPEN (the committed packet carries
            # five RATIFIED rows since DEC-RAT-01 — a ratified row keeps its
            # verdict_date, so the mutation must start from an OPEN row and
            # blank the date explicitly to trip the rule deterministically)
            row = next(r for r in rows if r["status"] == "OPEN")
            row["status"] = "RATIFIED"
            row["owner_verdict"] = "the owner's own answer"
            row["verdict_date"] = ""
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("RATIFIED requires both" in e for e in errors))

    def test_ratified_with_verdict_and_date_accepted(self):
        def good(rows):
            row = next(r for r in rows if r["decision_type"] == "policy_decision")
            row["status"] = "RATIFIED"
            row["owner_verdict"] = "the owner's own answer"
            row["verdict_date"] = "2027-01-05"
            return rows
        errors = self.mutated_validate(good)
        self.assertEqual(errors, [])

    def test_missing_source_path_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["decision_type"] == "policy_decision")
            row["source"] = "docs/audit/DOMAIN-DISCOVERY/DOMAIN-DISCOVERY-NOWHERE.md"
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("does not exist" in e for e in errors))

    def test_header_drift_rejected(self):
        _, rows = read_rows()
        fields = [f for f in dp.COLUMNS if f != "owner_verdict"]
        path = write_rows([{k: v for k, v in r.items() if k != "owner_verdict"} for r in rows],
                          fields=fields)
        errors = dp.validate(path, REPO)
        self.assertTrue(any("header" in e for e in errors))


if __name__ == "__main__":
    unittest.main()
