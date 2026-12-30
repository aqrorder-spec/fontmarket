"""Validates the ten DOMAIN-DISCOVERY reports — the WO Phase 1 gate.

Work order "28-Domain Completion, Commerce E2E, and Demo/Live-Site" (§4.2): every no-root
domain has a discovery report under docs/audit/DOMAIN-DISCOVERY/, each carrying the fourteen
required sections in order, the audited SHA, a ``DO NOT IMPLEMENT`` list, and closing with
exactly one ``SCOPE CLASSIFICATION:`` line whose value is a valid scope status. A report with
an unresolved business policy may not classify itself as MVP_REQUIRED (the acceptance rule
of §4.2) and no report may claim owner approval.

Stdlib only; no network; read-only.
"""
import os
import re
import sys

REPORTS_DIR = "docs/audit/DOMAIN-DISCOVERY"
# (file stem, register domain_id) — the ten no-root domains of the 28-row register.
REPORTS = [
    ("DOMAIN-DISCOVERY-CONTENT", "D05"),
    ("DOMAIN-DISCOVERY-LOCALIZATION-MULTI-CURRENCY", "D06"),
    ("DOMAIN-DISCOVERY-SERVICES-MARKETPLACE", "D09"),
    ("DOMAIN-DISCOVERY-MARKETING", "D12"),
    ("DOMAIN-DISCOVERY-TAX-COMPLIANCE", "D17"),
    ("DOMAIN-DISCOVERY-SUPPORT-DISPUTE", "D20"),
    ("DOMAIN-DISCOVERY-INTEGRATION-HUB", "D21"),
    ("DOMAIN-DISCOVERY-DEVELOPER-PUBLIC-API", "D22"),
    ("DOMAIN-DISCOVERY-AUTOMATION", "D24"),
    ("DOMAIN-DISCOVERY-OPERATIONS", "D26"),
]
SECTIONS = [
    "Executive finding",
    "Evidence searched",
    "Confirmed implementation vs. partial behavior",
    "Proposed bounded responsibilities and non-responsibilities",
    "Dependencies and allowed direction",
    "Candidate aggregates / entities / state machines",
    "Candidate commands / queries / events / contracts",
    "Persistence ownership, migrations, constraints",
    "Authorization, scope, abuse controls, audit, retention",
    "User-facing / admin workflows and failure states",
    "Business decisions needed",
    "MVP / post-MVP recommendation",
    "Test strategy",
    "DO NOT IMPLEMENT",
]
SCOPE_VALUES = {"MVP_REQUIRED", "POST_MVP", "OWNER_DECISION_REQUIRED", "OUT_OF_SCOPE_APPROVED"}
SHA = re.compile(r"\b[0-9a-f]{7,40}\b")
CLASSIFICATION = re.compile(r"^SCOPE CLASSIFICATION: (MVP_REQUIRED|POST_MVP|OWNER_DECISION_REQUIRED|OUT_OF_SCOPE_APPROVED) — .+$", re.M)


def validate(repo_root):
    """Returns the list of violations (empty = the report set is valid)."""
    errors = []
    base = os.path.join(repo_root, REPORTS_DIR)
    if not os.path.isdir(base):
        return [f"{REPORTS_DIR}/ does not exist"]
    present = sorted(f for f in os.listdir(base) if f.endswith(".md"))
    expected = sorted(stem + ".md" for stem, _ in REPORTS)
    for name in sorted(set(expected) - set(present)):
        errors.append(f"missing report: {REPORTS_DIR}/{name}")
    for name in sorted(set(present) - set(expected)):
        errors.append(f"unexpected file in {REPORTS_DIR}/: {name}")

    for stem, domain_id in REPORTS:
        path = os.path.join(base, stem + ".md")
        if not os.path.isfile(path):
            continue
        with open(path, encoding="utf-8") as handle:
            text = handle.read()

        for i, section in enumerate(SECTIONS, start=1):
            heading = f"## {i}. {section}"
            if heading not in text:
                errors.append(f"{stem}: missing section {i}. {section}")
        positions = [text.find(f"## {i}. {s}") for i, s in enumerate(SECTIONS, start=1)]
        if -1 not in positions and positions != sorted(positions):
            errors.append(f"{stem}: sections are out of the §4.2 order")

        if not SHA.search(text):
            errors.append(f"{stem}: no audited SHA recorded")

        lines = [l for l in CLASSIFICATION.findall(text)]
        if len(lines) != 1:
            errors.append(f"{stem}: expected exactly one 'SCOPE CLASSIFICATION:' line, found {len(lines)}")
        if text.count("SCOPE CLASSIFICATION:") != len(lines):
            errors.append(f"{stem}: malformed SCOPE CLASSIFICATION line")

        do_not = re.search(r"^## 14\. DO NOT IMPLEMENT\s*$(.*?)(?=^## |\Z)", text, re.M | re.S)
        if do_not is not None and not re.search(r"^\s*(?:[-*]|\d+\.)\s+\S", do_not.group(1), re.M):
            errors.append(f"{stem}: the DO NOT IMPLEMENT list is empty")

        decisions = re.search(r"^## 11\. Business decisions needed\s*$(.*?)(?=^## |\Z)", text, re.M | re.S)
        rec = re.search(r"^## 12\. MVP / post-MVP recommendation\s*$(.*?)(?=^## |\Z)", text, re.M | re.S)
        unresolved = decisions is not None and re.search(r"\bPROPOSED\b", decisions.group(1)) is not None
        if lines and lines[0] == "MVP_REQUIRED" and unresolved:
            errors.append(f"{stem}: MVP_REQUIRED while business decisions are still PROPOSED (unresolved policy)")
        if rec is not None and "owner approval status: NOT GRANTED" not in rec.group(1):
            errors.append(f"{stem}: the recommendation must state 'owner approval status: NOT GRANTED'")

        register = os.path.join(repo_root, "docs", "audit", "28-DOMAIN-IMPLEMENTATION-REGISTER.csv")
        if os.path.isfile(register) and domain_id not in open(register, encoding="utf-8").read():
            errors.append(f"{stem}: {domain_id} not present in the 28-domain register")
    return errors


def main(argv):
    root = argv[1] if len(argv) == 2 else os.getcwd()
    errors = validate(root)
    for e in errors:
        print("DISCOVERY VIOLATION: " + e)
    print(f"domain discovery reports: {'VALID' if not errors else 'INVALID'} ({len(errors)} violation(s))")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
