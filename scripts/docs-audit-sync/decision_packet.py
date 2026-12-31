"""Validates docs/audit/PHASE2-SCOPE-DECISION-PACKET.csv — the WO Phase 2
ratification-surface gate.

The work order's Phase 2 (§5) is gated: no missing-domain implementation may
start while the domain's scope is OWNER_DECISION_REQUIRED and its policies
are OPEN. The packet is the one surface the owner fills to unblock it — and
this gate keeps the packet honest, mechanically:

- exactly 10 scope_decision rows, one per no-root domain of the 28-domain
  register (NO_ROOT or CROSS_CUTTING_ONLY), matching ids and names;
- exactly the set of DEC ids PROPOSED in the ten DOMAIN-DISCOVERY reports
  (first-hand extraction: DEC-020..027 + DEC-031..048; ids 028-030 were
  never assigned) — every id once, none invented, none dropped;
- every policy row cites a real discovery report that actually contains the
  id (the question is the report's own table row, never re-authored);
- no verdict may be pre-filled: ``owner_verdict`` and ``verdict_date`` stay
  blank while ``status`` is OPEN — an agent never closes an owner gate
  (WO §14);
- a ratification, once it lands, must carry both verdict and date (the
  status may only move to RATIFIED with both present).

Stdlib only; read-only; no network.
"""
import csv
import glob
import os
import re
import sys

COLUMNS = ["item_id", "decision_type", "domain", "question", "options",
           "source", "existing_dec_dependencies", "unblocks_when_ratified",
           "owner_verdict", "verdict_date", "status"]
DEC_ID = re.compile(r"^DEC-\d{3}$")
SCOPE_ID = re.compile(r"^SCOPE-D\d{2}$")
DISCOVERY_GLOB = "docs/audit/DOMAIN-DISCOVERY/*.md"
REGISTER = "docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv"
NO_ROOT = {"NO_ROOT", "CROSS_CUTTING_ONLY"}


def proposed_ids(repo_root):
    """The DEC ids proposed in the ten discovery reports (first-hand)."""
    ids = set()
    for path in glob.glob(os.path.join(repo_root, DISCOVERY_GLOB)):
        with open(path, encoding="utf-8") as handle:
            for match in re.finditer(r"DEC-(\d{3})", handle.read()):
                if int(match.group(1)) >= 20:
                    ids.add("DEC-" + match.group(1))
    return ids


def validate(packet_path, repo_root):
    """Returns the violation list (empty = the packet is valid)."""
    errors = []
    with open(packet_path, encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        if reader.fieldnames != COLUMNS:
            return ["header must be exactly: " + ", ".join(COLUMNS)]
        rows = list(reader)

    if any(r["item_id"] == "" for r in rows) or \
            len({r["item_id"] for r in rows}) != len(rows):
        errors.append("item_id values must be unique and non-empty")

    scope = [r for r in rows if r["decision_type"] == "scope_decision"]
    policy = [r for r in rows if r["decision_type"] == "policy_decision"]
    other = [r for r in rows if r["decision_type"] not in ("scope_decision", "policy_decision")]
    if other:
        errors.append("unknown decision_type rows: " + ", ".join(r["item_id"] for r in other))

    # --- the 10 scope rows vs the register's no-root domains ---
    register_path = os.path.join(repo_root, REGISTER)
    if os.path.isfile(register_path):
        with open(register_path, encoding="utf-8", newline="") as handle:
            reg = [r for r in csv.DictReader(handle) if r["implementation_status"] in NO_ROOT]
        want = {("SCOPE-" + r["domain_id"]): r["domain_id"] + " " + r["domain_name"] for r in reg}
        got = {r["item_id"]: r["domain"] for r in scope}
        if set(want) != set(got):
            errors.append("scope rows must cover exactly the register's no-root domains "
                          f"(missing: {sorted(set(want) - set(got))}; extra: {sorted(set(got) - set(want))})")
        for key in set(want) & set(got):
            if want[key] != got[key]:
                errors.append(f"{key}: domain {got[key]!r} differs from the register's {want[key]!r}")
    else:
        errors.append("the 28-domain register is missing: " + REGISTER)

    # --- the 26 policy rows vs the reports' proposed ids ---
    proposals = proposed_ids(repo_root)
    got_ids = [r["item_id"] for r in policy]
    if set(got_ids) != proposals:
        errors.append("policy rows must carry exactly the discovery reports' proposed ids "
                      f"(missing: {sorted(proposals - set(got_ids))}; "
                      f"extra: {sorted(set(got_ids) - proposals)})")
    if len(got_ids) != len(set(got_ids)):
        errors.append("duplicate policy ids")

    # --- each policy row cites a real report that contains the id ---
    for r in policy:
        src = r["source"]
        if not src.startswith("docs/audit/DOMAIN-DISCOVERY/"):
            errors.append(f"{r['item_id']}: source must cite a DOMAIN-DISCOVERY report, got {src!r}")
            continue
        path = os.path.join(repo_root, src)
        if not os.path.isfile(path):
            errors.append(f"{r['item_id']}: source path does not exist: {src}")
            continue
        with open(path, encoding="utf-8") as handle:
            if r["item_id"] not in handle.read():
                errors.append(f"{r['item_id']}: its source report {src} does not cite the id")

    # --- no pre-filled verdicts; ratifications must be complete ---
    for r in rows:
        verdict, date, status = r["owner_verdict"].strip(), r["verdict_date"].strip(), r["status"].strip()
        if status == "OPEN":
            if verdict or date:
                errors.append(f"{r['item_id']}: status OPEN but a verdict is pre-filled — "
                              f"an agent may never close an owner gate")
        elif status == "RATIFIED":
            if not verdict or not date:
                errors.append(f"{r['item_id']}: RATIFIED requires both owner_verdict and verdict_date")
        else:
            errors.append(f"{r['item_id']}: status must be OPEN or RATIFIED, got {status!r}")
        if not (r["question"].strip() and r["source"].strip()
               and r["unblocks_when_ratified"].strip()):
            errors.append(f"{r['item_id']}: question/source/unblocks must all be filled")

    return errors


def main(argv):
    if len(argv) != 3:
        print("usage: decision_packet.py <packet.csv> <repo_root>", file=sys.stderr)
        return 2
    errors = validate(argv[1], argv[2])
    for error in errors:
        print("DECISION PACKET VIOLATION: " + error)
    print(f"phase-2 decision packet: {'VALID' if not errors else 'INVALID'} ({len(errors)} violation(s))")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
