"""The module flow-acceptance matrix gate (WO Phase 7 §10.1/§10.2): the
committed matrix is valid under every rule the work order names, and each rule
is enforced on a mutated copy — the nineteen-column contract, unique flow ids,
enum vocabulary, path existence, CI-row completeness, owner-row blockers, the
historical label for stale SHAs, and the run-ID/job cross-check against a
synthetic ACTIONS-EVIDENCE-INDEX.
"""
import csv
import json
import os
import sys
import tempfile
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
REPO = os.path.dirname(os.path.dirname(SRC))
sys.path.insert(0, SRC)

import flow_matrix as fm  # noqa: E402

MATRIX = os.path.join(REPO, "docs", "audit", "MODULE-FLOW-ACCEPTANCE.csv")
# The committed matrix's own citations, derived from the file so the
# synthetic scenarios stay valid across the batch-refresh pattern (code
# head -> docs evidence commit): the CI rows' current SHA and run.
CI_JOB = "PHP 8.4 / CI4 4.7"
BROWSER_JOB = "PHP 8.4 / agent-browser — five journeys on the isolated app"


def committed_ci():
    """The (code_sha, ci_run) the committed matrix's CI rows cite."""
    _, rows = read_rows()
    for r in rows:
        if r["evidence_tier"] == "CI_PASS" and r["job_name"] == CI_JOB:
            return r["code_sha"], int(r["ci_run"])
    raise AssertionError("no CI row in the committed matrix")


def committed_browser():
    """The (code_sha, run) the committed matrix's browser rows cite."""
    _, rows = read_rows()
    for r in rows:
        if r["evidence_tier"] == "CI_PASS" and r["test_type"] == "browser":
            return r["code_sha"], int(r["ci_run"])
    raise AssertionError("no browser row in the committed matrix")


def read_rows():
    with open(MATRIX, encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        return list(reader.fieldnames), list(reader)


def write_rows(rows, fields=None):
    fields = fields or fm.COLUMNS
    fd, path = tempfile.mkstemp(suffix=".csv")
    with os.fdopen(fd, "w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=fields, lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)
    return path


def synthetic_index(*runs):
    index = {"code_evidence_sha": CURRENT_SHA, "workflow_runs": list(runs)}
    fd, path = tempfile.mkstemp(suffix=".json")
    with os.fdopen(fd, "w") as handle:
        json.dump(index, handle)
    return path


CI_INDEX_RUN = {"run_id": committed_ci()[1], "conclusion": "success",
                "head_sha": committed_ci()[0],
                "jobs": [{"name": CI_JOB, "conclusion": "success"}]}
BROWSER_RUN = committed_browser()[1]
BROWSER_INDEX_RUN = {"run_id": BROWSER_RUN, "conclusion": "success",
                     "head_sha": committed_browser()[0],
                     "jobs": [{"name": BROWSER_JOB, "conclusion": "success"}]}
CURRENT_SHA = committed_ci()[0]


class CommittedMatrix(unittest.TestCase):
    def test_valid_structurally_and_against_the_tree(self):
        errors, _ = fm.validate(MATRIX, REPO)
        self.assertEqual(errors, [])
        fields, rows = read_rows()
        self.assertEqual(fields, fm.COLUMNS)
        self.assertEqual(len(rows), 114)

    def test_every_ci_row_is_bound_and_every_owner_row_blocked(self):
        _, rows = read_rows()
        for r in rows:
            if r["evidence_tier"] == "CI_PASS":
                self.assertTrue(fm.SHA.match(r["code_sha"]), r["flow_id"])
                self.assertTrue(fm.RUN_ID.match(r["ci_run"]), r["flow_id"])
                self.assertTrue(r["job_name"].strip(), r["flow_id"])
                self.assertTrue(r["artifact_or_log"].strip(), r["flow_id"])
            if r["evidence_tier"] in fm.NON_EXECUTABLE_TIERS:
                self.assertFalse(r["ci_run"].strip(), r["flow_id"])
                self.assertTrue(r["owner_blocker"].strip(), r["flow_id"])

    def test_valid_against_a_synthetic_evidence_index(self):
        index = synthetic_index(CI_INDEX_RUN, BROWSER_INDEX_RUN)
        errors, _ = fm.validate(MATRIX, REPO, code_evidence_sha=CURRENT_SHA,
                                evidence_index=index)
        self.assertEqual(errors, [])


class RulesEnforced(unittest.TestCase):
    def mutated_validate(self, mutate, fields=None, **kwargs):
        _, rows = read_rows()
        path = write_rows(mutate([dict(r) for r in rows]), fields=fields)
        return fm.validate(path, REPO, **kwargs)[0]

    def test_missing_column_rejected(self):
        def drop(rows):
            for r in rows:
                r.pop("job_name")
            return rows
        fields = [f for f in fm.COLUMNS if f != "job_name"]
        errors = self.mutated_validate(drop, fields=fields)
        self.assertTrue(any("header" in e for e in errors))

    def test_duplicate_flow_id_rejected(self):
        errors = self.mutated_validate(lambda rows: rows[:1] + rows)
        self.assertTrue(any("duplicate flow_id" in e for e in errors))

    def test_bad_enum_rejected(self):
        def bad(rows):
            rows[0]["test_type"] = "smoke-test"
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("test_type" in e for e in errors))

    def test_missing_path_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "CI_PASS")
            row["test_path"] = "tests/feature/Modules/Nowhere/MissingTest.php"
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("does not exist" in e for e in errors))

    def test_prose_suffix_on_a_path_is_not_a_missing_path(self):
        def keep(rows):
            row = next(r for r in rows if r["evidence_tier"] == "BLOCKED")
            row["test_path"] = "docs/SDD_LEDGER.md section 2 (DEC-006)"
            return rows
        errors = self.mutated_validate(keep)
        self.assertEqual(errors, [])

    def test_ci_row_without_run_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "CI_PASS")
            row["ci_run"] = ""
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("requires a numeric ci_run" in e for e in errors))

    def test_owner_row_without_blocker_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "BLOCKED")
            row["owner_blocker"] = ""
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("requires owner_blocker" in e for e in errors))

    def test_no_test_marker_on_executed_row_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "CI_PASS")
            row["test_path"] = "(no test - business decision)"
            return rows
        errors = self.mutated_validate(bad)
        self.assertTrue(any("only legal on a NOT_RUN/BLOCKED row" in e for e in errors))

    def test_stale_sha_without_historical_label_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "CI_PASS"
                       and r["job_name"] == CI_JOB)
            row["code_sha"] = "1111111"
            row["artifact_or_log"] = "actions/runs/%d" % committed_ci()[1]
            return rows
        errors = self.mutated_validate(bad, code_evidence_sha=CURRENT_SHA)
        self.assertTrue(any("stale evidence" in e for e in errors))

    def test_stale_sha_with_historical_label_accepted(self):
        def good(rows):
            for r in rows:
                if r["evidence_tier"] == "CI_PASS":
                    r["code_sha"] = "63a79e5"
                    r["artifact_or_log"] = "historical @ 63a79e5 (labeled)"
            return rows
        errors = self.mutated_validate(good, code_evidence_sha=CURRENT_SHA)
        self.assertEqual([e for e in errors if "stale" in e], [])

    def test_run_not_in_index_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "CI_PASS"
                       and r["job_name"] == CI_JOB)
            row["ci_run"] = "999999999"
            row["artifact_or_log"] = "actions/runs/999999999"
            return rows
        index = synthetic_index(CI_INDEX_RUN, BROWSER_INDEX_RUN)
        errors = self.mutated_validate(bad, code_evidence_sha=CURRENT_SHA,
                                       evidence_index=index)
        self.assertTrue(any("not among the collected runs" in e for e in errors))

    def test_job_name_not_a_successful_job_rejected(self):
        def bad(rows):
            row = next(r for r in rows if r["evidence_tier"] == "CI_PASS"
                       and r["job_name"] == CI_JOB)
            row["job_name"] = "Some Other Job"
            return rows
        index = synthetic_index(CI_INDEX_RUN, BROWSER_INDEX_RUN)
        errors = self.mutated_validate(bad, code_evidence_sha=CURRENT_SHA,
                                       evidence_index=index)
        self.assertTrue(any("is not a successful job" in e for e in errors))

    def test_skipped_conclusion_is_never_a_pass(self):
        index = synthetic_index(dict(CI_INDEX_RUN, conclusion="skipped"),
                                BROWSER_INDEX_RUN)
        errors, _ = fm.validate(MATRIX, REPO, code_evidence_sha=CURRENT_SHA,
                               evidence_index=index)
        self.assertTrue(any("conclusion is 'skipped'" in e for e in errors))

    def test_run_at_another_sha_never_proves_a_row(self):
        index = synthetic_index(dict(CI_INDEX_RUN, head_sha="1" * 40),
                                BROWSER_INDEX_RUN)
        errors, _ = fm.validate(MATRIX, REPO, code_evidence_sha=CURRENT_SHA,
                                evidence_index=index)
        self.assertTrue(any("does not match the row's code_sha" in e for e in errors))


if __name__ == "__main__":
    unittest.main()
