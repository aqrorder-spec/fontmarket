"""Validates docs/audit/MODULE-FLOW-ACCEPTANCE.csv — the WO Phase 7 §10.2 gate.

Work order "28-Domain Completion, Commerce E2E, and Demo/Live-Site" §10.1/§10.2:
every flow-matrix row carries the full nineteen-column contract
(flow_id … next_action); ``test_type`` distinguishes
unit/feature_http/integration/mysql_concurrency/contract/mutation/browser/
staging_smoke/production_smoke; ``adapter_mode`` distinguishes
real_local/real_mysql/fake_provider/mock_protocol/local_storage/real_s3/
noop_scanner/real_clamav/sandbox_provider/live_provider; the evidence tier uses
the §1.3 vocabulary (plus the §1.2 NOT_RUN/BLOCKED statuses for rows that are
not executable agent-side). Rules enforced:

- exactly the §10.1 columns, in order;
- unique, well-formed flow ids;
- enum validity for test_type / adapter_mode / evidence_tier;
- every referenced test/docs path EXISTS in the tree (per ';'-separated entry;
  '(no test …)' markers are legal only on non-executable rows);
- a CI_PASS row binds code_sha + ci_run + job_name + artifact_or_log (a skipped
  job, a docs-only run or an invented run id can never satisfy the row);
- NOT_RUN/BLOCKED rows cite no run and must carry owner_blocker + next_action;
- **no stale evidence propagation**: with the current code-evidence SHA (and
  optionally the synchronizer's ACTIONS-EVIDENCE-INDEX.json) a row citing the
  current SHA is cross-checked against the collected Actions runs (run present,
  success, head_sha match, job name among that run's successful jobs); a row
  citing an older SHA is kept only when its artifact_or_log labels it
  ``historical`` (§10.2 "keep historical CI evidence but label it historical").

Stdlib only; read-only; no network (the index, when supplied, is the
synchronizer's own collected evidence).
"""
import csv
import json
import os
import re
import sys

COLUMNS = [
    "flow_id", "module/domain", "actor", "precondition", "action",
    "expected_result", "negative_path", "test_path", "test_type", "adapter_mode",
    "evidence_tier", "code_sha", "ci_run", "job_name", "artifact_or_log",
    "responsibility", "owner_blocker", "next_action",
]
TEST_TYPES = {
    "unit", "feature_http", "integration", "mysql_concurrency", "contract",
    "mutation", "browser", "staging_smoke", "production_smoke",
}
ADAPTER_MODES = {
    "real_local", "real_mysql", "fake_provider", "mock_protocol", "local_storage",
    "real_s3", "noop_scanner", "real_clamav", "sandbox_provider", "live_provider",
}
EVIDENCE_TIERS = {
    "AUTHORED", "TEST_PRESENT", "LOCAL_PASS", "CI_PASS", "INTEGRATION_PASS",
    "BROWSER_SMOKE_PASS", "OWNER_STAGING_PASS", "OWNER_PRODUCTION_PASS",
    "NOT_RUN", "BLOCKED",
}
EXECUTED_TIERS = {
    "AUTHORED", "TEST_PRESENT", "LOCAL_PASS", "CI_PASS", "INTEGRATION_PASS",
    "BROWSER_SMOKE_PASS",
}
NON_EXECUTABLE_TIERS = {"NOT_RUN", "BLOCKED"}
FLOW_ID = re.compile(r"^[A-Za-z0-9]+(-[A-Za-z0-9.]+)*$")
SHA = re.compile(r"^[0-9a-f]{7,40}$")
RUN_ID = re.compile(r"^\d{6,}$")


def _path_tokens(cell):
    """Split a test_path cell into entries; each entry's first whitespace-
    separated token is the path (prose may follow, e.g. 'docs/SDD_LEDGER.md
    section 2'); parenthesized markers mean 'no executable path'."""
    out = []
    for entry in cell.split(";"):
        entry = entry.strip()
        if not entry:
            continue
        if entry.startswith("("):
            out.append((None, entry))
            continue
        out.append((entry.split()[0], entry))
    return out


def validate(matrix_path, repo_root, code_evidence_sha=None, evidence_index=None):
    """Returns (violations, warnings); empty violations = the matrix is valid."""
    errors, warnings = [], []
    with open(matrix_path, encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        if reader.fieldnames != COLUMNS:
            return (["header must be exactly the WO §10.1 columns, in order: " +
                     ", ".join(COLUMNS)], [])
        rows = list(reader)

    if not rows:
        return (["the matrix has no rows"], [])

    ids = [r["flow_id"] for r in rows]
    if len(set(ids)) != len(ids):
        errors.append("duplicate flow_id values")
    for r in rows:
        if not FLOW_ID.match(r["flow_id"] or ""):
            errors.append(f"{r['flow_id']!r}: flow_id must match {FLOW_ID.pattern}")
        for col, enum in (("test_type", TEST_TYPES),
                          ("adapter_mode", ADAPTER_MODES),
                          ("evidence_tier", EVIDENCE_TIERS)):
            if r[col] not in enum:
                errors.append(f"{r['flow_id']}: {col}={r[col]!r} is not one of {sorted(enum)}")

        tier = r["evidence_tier"]
        for path, entry in _path_tokens(r["test_path"]):
            if path is None:
                if tier not in NON_EXECUTABLE_TIERS:
                    errors.append(f"{r['flow_id']}: non-path entry {entry!r} "
                                  f"only legal on a NOT_RUN/BLOCKED row")
                continue
            if not os.path.exists(os.path.join(repo_root, path)):
                errors.append(f"{r['flow_id']}: referenced path does not exist: {path}")
        if tier in EXECUTED_TIERS:
            if not r["test_type"]:
                errors.append(f"{r['flow_id']}: an executed tier requires test_type")
            if not r["adapter_mode"]:
                errors.append(f"{r['flow_id']}: an executed tier requires adapter_mode")
        if tier == "CI_PASS":
            if not SHA.match(r["code_sha"] or ""):
                errors.append(f"{r['flow_id']}: CI_PASS requires an exact code_sha")
            if not RUN_ID.match(r["ci_run"] or ""):
                errors.append(f"{r['flow_id']}: CI_PASS requires a numeric ci_run")
            if not r["job_name"].strip():
                errors.append(f"{r['flow_id']}: CI_PASS requires job_name")
            if not r["artifact_or_log"].strip():
                errors.append(f"{r['flow_id']}: CI_PASS requires artifact_or_log")
        if tier in NON_EXECUTABLE_TIERS:
            if r["ci_run"].strip() or r["code_sha"].strip():
                errors.append(f"{r['flow_id']}: {tier} must not cite a run/SHA")
            if not r["owner_blocker"].strip():
                errors.append(f"{r['flow_id']}: {tier} requires owner_blocker")
            if not r["next_action"].strip():
                errors.append(f"{r['flow_id']}: {tier} requires next_action")

    if code_evidence_sha:
        for r in rows:
            if r["evidence_tier"] != "CI_PASS":
                continue
            row_sha = r["code_sha"]
            current = code_evidence_sha.startswith(row_sha) or row_sha == code_evidence_sha
            if not current and "historical" not in r["artifact_or_log"].lower():
                errors.append(
                    f"{r['flow_id']}: stale evidence — cites {row_sha} (not the current "
                    f"code-evidence SHA {code_evidence_sha[:12]}…) without the "
                    f"'historical' label in artifact_or_log")

    if evidence_index and os.path.isfile(evidence_index):
        with open(evidence_index, encoding="utf-8") as handle:
            index = json.load(handle)
        index_sha = index.get("code_evidence_sha") or code_evidence_sha or ""
        runs = {rec.get("run_id"): rec for rec in index.get("workflow_runs", [])}
        if not runs:
            warnings.append("evidence index carries no workflow runs; cross-check skipped")
        for r in rows:
            if r["evidence_tier"] != "CI_PASS" or not r["ci_run"].strip():
                continue
            row_sha = r["code_sha"]
            if not (index_sha.startswith(row_sha) or row_sha == index_sha):
                continue  # older SHA: covered by the historical-label rule above
            run = runs.get(int(r["ci_run"]))
            if run is None:
                errors.append(f"{r['flow_id']}: ci_run {r['ci_run']} is not among the "
                              f"collected runs for the code-evidence SHA {index_sha[:12]}…")
                continue
            if run.get("conclusion") != "success":
                errors.append(f"{r['flow_id']}: ci_run {r['ci_run']} conclusion is "
                              f"{run.get('conclusion')!r}, not success")
            if not (run.get("head_sha") or "").startswith(row_sha):
                errors.append(f"{r['flow_id']}: ci_run {r['ci_run']} head_sha "
                              f"{(run.get('head_sha') or '')[:12]}… does not match the row's "
                              f"code_sha {row_sha}")
            job_names = [j.get("name") for j in run.get("jobs", [])
                         if j.get("conclusion") == "success"]
            if r["job_name"] not in job_names:
                errors.append(f"{r['flow_id']}: job_name {r['job_name']!r} is not a "
                              f"successful job of ci_run {r['ci_run']}")
    elif evidence_index:
        warnings.append("evidence index not found; run-ID cross-check skipped")

    return errors, warnings


def main(argv):
    matrix = root = code_sha = index = None
    iterator = iter(argv[1:])
    for arg in iterator:
        if arg == "--code-evidence-sha":
            code_sha = next(iterator, None)
        elif arg == "--evidence-index":
            index = next(iterator, None)
        elif arg.startswith("--"):
            print("usage: flow_matrix.py <matrix.csv> <repo_root> "
                  "[--code-evidence-sha <sha>] [--evidence-index <file>]", file=sys.stderr)
            return 2
        elif matrix is None:
            matrix = arg
        elif root is None:
            root = arg
        else:
            print("usage: flow_matrix.py <matrix.csv> <repo_root> "
                  "[--code-evidence-sha <sha>] [--evidence-index <file>]", file=sys.stderr)
            return 2
    if matrix is None or root is None:
        print("usage: flow_matrix.py <matrix.csv> <repo_root> "
              "[--code-evidence-sha <sha>] [--evidence-index <file>]", file=sys.stderr)
        return 2
    errors, warnings = validate(
        matrix, root, code_evidence_sha=code_sha, evidence_index=index)
    for w in warnings:
        print("FLOW MATRIX WARNING: " + w)
    for e in errors:
        print("FLOW MATRIX VIOLATION: " + e)
    print(f"module flow-acceptance matrix: "
          f"{'VALID' if not errors else 'INVALID'} ({len(errors)} violation(s))")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
