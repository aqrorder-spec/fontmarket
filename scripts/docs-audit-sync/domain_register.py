"""Validates docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv — the WO Phase 0 gate.

Work order "28-Domain Completion, Commerce E2E, and Demo/Live-Site" (Task 0.2):
exactly 28 unique target-domain rows; valid status enums; a real ``module_root``
directory; an explicit decision (or the recorded ABSENCE of one) behind every
deferral; no ``COMPLETE`` status unsupported by evidence; every row cites the
versioned architecture SSOT (``docs/architecture/…28_modules.md``) — the WO's
"identified and versioned" criterion, made mechanical. The register is also
cross-checked against the synchronizer's own machine registry
(``.github/audit/module-registry.json``) so the denominator has ONE source: the
ids, names and roots must agree row for row.

Stdlib only; no network; read-only.
"""
import csv
import json
import os
import re
import sys

REQUIRED_COLUMNS = [
    "domain_id", "domain_name", "architecture_source", "scope_status", "scope_record",
    "implementation_status", "module_root", "related_existing_roots", "cross_cutting_evidence",
    "owner_decision_ids", "dependencies", "agent_owner", "acceptance_document", "evidence_paths",
    "evidence_sha", "agent_evidence_status", "production_status", "architecture_status",
    "business_policy_status", "next_action", "blocker", "notes",
]
ENUMS = {
    "scope_status": {"MVP_REQUIRED", "POST_MVP", "OWNER_DECISION_REQUIRED", "OUT_OF_SCOPE_APPROVED", "UNKNOWN"},
    "implementation_status": {"IMPLEMENTED", "PARTIAL", "NO_ROOT", "CROSS_CUTTING_ONLY", "NOT_STARTED"},
    "agent_evidence_status": {"NOT_RUN", "TEST_PRESENT", "LOCAL_PASS", "CI_PASS", "BLOCKED", "FAIL"},
    "production_status": {"NOT_REQUIRED", "OWNER_PENDING", "STAGING_VERIFIED", "PRODUCTION_VERIFIED", "BLOCKED"},
    "architecture_status": {"CONFORMANT", "DRIFT", "EXCEPTION_APPROVED", "NOT_REVIEWED"},
    "business_policy_status": {"DECIDED", "OPEN", "NOT_APPLICABLE"},
}
STATUS_COLUMNS = list(ENUMS)
ROOTED = {"IMPLEMENTED", "PARTIAL"}
EVIDENCED = {"TEST_PRESENT", "LOCAL_PASS", "CI_PASS"}
OWNER_VERIFIED = {"STAGING_VERIFIED", "PRODUCTION_VERIFIED"}
DEFERRED = {"POST_MVP", "OUT_OF_SCOPE_APPROVED"}
DECISION_CITE = re.compile(r"PRD|ADR-\d+|DEC-\d+")
SHA = re.compile(r"^[0-9a-f]{7,40}$")
REGISTRY = ".github/audit/module-registry.json"
SSOT = "docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md"
DOMAIN_COUNT = 28


def validate(register_path, repo_root):
    """Returns the list of violations (empty = the register is valid)."""
    errors = []
    with open(register_path, encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        missing = [c for c in REQUIRED_COLUMNS if c not in (reader.fieldnames or [])]
        if missing:
            return ["missing columns: " + ", ".join(missing)]
        rows = list(reader)

    if len(rows) != DOMAIN_COUNT:
        errors.append(f"expected exactly {DOMAIN_COUNT} rows, found {len(rows)}")

    ids = [r["domain_id"] for r in rows]
    if len(set(ids)) != len(ids):
        errors.append("duplicate domain_id values")
    for r in rows:
        if not re.fullmatch(r"D\d{2}", r["domain_id"]):
            errors.append(f"{r['domain_id']!r}: domain_id must match D<two digits>")

    if not os.path.isfile(os.path.join(repo_root, SSOT)):
        errors.append(f"the architecture SSOT is not versioned in the repo: {SSOT}")
    for r in rows:
        if SSOT not in r["architecture_source"]:
            errors.append(f"{r['domain_id']}: architecture_source must cite the versioned SSOT ({SSOT})")

    registry_path = os.path.join(repo_root, REGISTRY)
    if os.path.isfile(registry_path):
        with open(registry_path, encoding="utf-8") as handle:
            modules = json.load(handle)["modules"]
        by_id = {"D" + m["id"]: m for m in modules}
        if set(by_id) != set(ids):
            errors.append("domain_id set differs from " + REGISTRY)
        for r in rows:
            m = by_id.get(r["domain_id"])
            if m is None:
                continue
            if r["domain_name"] != m["name"]:
                errors.append(f"{r['domain_id']}: name {r['domain_name']!r} differs from the registry {m['name']!r}")
            expected_root = m["roots"][0] if m["roots"] else ""
            if r["module_root"] != expected_root:
                errors.append(f"{r['domain_id']}: module_root {r['module_root']!r} differs from the registry {expected_root!r}")

    for r in rows:
        did = r["domain_id"]
        for col in STATUS_COLUMNS:
            if r[col] not in ENUMS[col]:
                errors.append(f"{did}: {col}={r[col]!r} is not one of {sorted(ENUMS[col])}")
        for col in STATUS_COLUMNS:
            if "COMPLETE" in r[col].upper():
                errors.append(f"{did}: {col} carries 'COMPLETE' — status is never a single completion claim")
        root = r["module_root"]
        if root and not os.path.isdir(os.path.join(repo_root, root)):
            errors.append(f"{did}: module_root {root!r} is not a directory in the tree")
        if r["implementation_status"] in ROOTED and not root:
            errors.append(f"{did}: {r['implementation_status']} requires a module_root")
        if r["implementation_status"] == "NO_ROOT" and root:
            errors.append(f"{did}: NO_ROOT must not name a module_root")
        record = r["scope_record"].strip()
        if not record:
            errors.append(f"{did}: scope_record is empty — every disposition cites its record or its absence")
        elif r["scope_status"] in DEFERRED and not DECISION_CITE.search(record):
            errors.append(f"{did}: {r['scope_status']} must reference an owner decision (PRD/ADR/DEC)")
        if r["agent_evidence_status"] in EVIDENCED:
            if not r["evidence_paths"].strip():
                errors.append(f"{did}: {r['agent_evidence_status']} requires evidence_paths")
            if not SHA.match(r["evidence_sha"].strip()):
                errors.append(f"{did}: {r['agent_evidence_status']} requires an exact evidence_sha")
        if r["production_status"] in OWNER_VERIFIED and not r["evidence_paths"].strip():
            errors.append(f"{did}: {r['production_status']} requires evidence_paths")
        for col in ("owner_decision_ids", "next_action", "blocker", "notes"):
            if not r[col].strip():
                errors.append(f"{did}: {col} is empty")
    return errors


def main(argv):
    if len(argv) not in (2, 3):
        print("usage: domain_register.py <register.csv> [repo_root]", file=sys.stderr)
        return 2
    register = argv[1]
    root = argv[2] if len(argv) == 3 else os.getcwd()
    errors = validate(register, root)
    for e in errors:
        print("REGISTER VIOLATION: " + e)
    print(f"28-domain register: {'VALID' if not errors else 'INVALID'} ({len(errors)} violation(s))")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
