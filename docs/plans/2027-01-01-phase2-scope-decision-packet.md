# PHASE2-DEC-PACKET — the scope & policy ratification packet (SPEC / PLAN / SDD)

**Source:** the user's Phase 2 line, 2027-01-01: "Phase 2 — bangun domain MVP yang hilang ⬜ belum mulai; disepakati scope: 10 OWNER_DECISION_REQUIRED + 25 DEC id usulan." The first-hand count of proposed DEC ids across the ten DOMAIN-DISCOVERY reports is **26** (DEC-020..027 + DEC-031..048; ids 028–030 were never assigned — a gap, recorded); the inventory's Phase 1 note once said 28. The packet reconciles all three numbers and records the first-hand enumeration as authoritative.
**Entry state (first-hand this session):** remote `main` HEAD `48223f6` (PM-RIDER-02 close); code-carrying `f97dd48` (CI `53038269510`, Browser `53038269495`, Schema `53038269593`, all success, verified through the jobs API); Docs Audit Sync `53041558330` success — the §10.2 gate green with the historical labels.
**Boundary (the WO's own rule — §5/§11/§14):** none of the ten no-root domains is approved `MVP_REQUIRED`; every one is `OWNER_DECISION_REQUIRED` with `business_policy_status=OPEN`. **No domain implementation may start** and no placeholder root may be created. The executable Phase 2 work is therefore the *ratification infrastructure*: one machine-checkable decision surface the owner fills once, domain by domain.

## 0. SPEC

1. **`docs/audit/PHASE2-SCOPE-DECISION-PACKET.csv`** — one row per decision the owner owes: 10 domain-scope rows (the register's no-root domains; options `MVP_REQUIRED` / `POST_MVP` / `OUT_OF_SCOPE_APPROVED`) + 26 policy rows (the proposed DEC ids, each with its question text extracted from its discovery report, its source report, and the domain(s) it gates). Every row carries `status=OPEN`, an `owner_verdict` column left blank, and an `unblocks` column naming what becomes executable when the verdict lands.
2. **`docs/audit/PHASE2-SCOPE-DECISION-PACKET.md`** — the human surface: how to ratify (one line per row: verdict + date + signature), the per-domain blocks (scope question, the proposed DECs, existing-DEC dependencies like DEC-008/010/012, what unblocks), and the explicit reconciliation 25 vs 26 vs 28.
3. **A validator `scripts/docs-audit-sync/decision_packet.py` + self-test** — the mechanical completeness gate: exactly 10 scope rows matching the register's no-root domain ids; every `DEC-0NNN` id proposed in the ten discovery reports appears exactly once (and every packet policy row traces to a real report citation); no verdict column may be pre-filled (nothing ratified by the agent); every cited source path exists. Wired into Docs Audit Sync (per Lesson 53: the tooling rides the code-carrying commit).
4. **Ledger + tracking updates:** SDD_LEDGER §2 gains the PROPOSED register (26 ids, each marked PROPOSED — never DECIDED); the 28-domain register's ten no-root rows point their `next_action` at the packet; the inventory §18 block records the batch; PROGRESS + MEMORY rows follow.

### Non-goals

- No module root, no code, no migration (zero schema paths — PK/FK posture untouched); no decision recorded or implied; no credential; the matrix/register evidence citations unchanged (the historical labels stand).

## 1. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Extract the 26 proposal rows (done above — first-hand, per report) | the extraction script's output committed as the packet CSV |
| 2 | Author the packet md + csv | validator green locally |
| 3 | Author validator + self-test; wire into docs-audit-sync.yml | 211+ lanes green locally; the workflow step runs on push |
| 4 | Update ledger §2 (PROPOSED ids), register next_actions, inventory §18, PROGRESS, MEMORY | all three existing validators stay green |
| 5 | One code-carrying commit (tooling + packet + docs) → push (PAT) | CI + sync green at the head, read through the jobs API |
| 6 | Close-out: session report + agent memory | — |

## 2. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| The packet is the single ratification surface | one CSV + one md | the ledger sweep D8's register-fragmentation complaint; the owner signs one place |
| Agent may not pre-fill `owner_verdict` | enforced by the validator | WO §14: never mark an owner gate closed |
| Question text source | the discovery reports' own proposal rows (first table cell) | nothing re-authored, nothing invented — the questions are the auditors' recorded ones |
| The count reconciliation | 26 first-hand (020–027 + 031–048; 028–030 never assigned); the user's 25 and the inventory's 28 recorded as prior readings | every number stated with its basis |
| Scope options per domain | `MVP_REQUIRED` / `POST_MVP` / `OUT_OF_SCOPE_APPROVED` (+ explicit `OWNER_DECISION_REQUIRED` = leave OPEN) | the register's own vocabulary |
| What unblocks on ratification | per-domain: the WO §5 implementation plan becomes writable; the DEC answers gate the domain's frozen seams | the WO's own gate order |

## 3. Acceptance criteria

- [ ] The packet CSV: 10 scope rows + 26 policy rows, all `status=OPEN`, verdict column empty.
- [ ] The validator enforces the completeness + no-prefill rules; wired into CI (Docs Audit Sync); self-test green.
- [ ] The 26 PROPOSED ids recorded in SDD_LEDGER §2 (PROPOSED — never decided).
- [ ] Zero code/schema/workflow-application paths beyond the validator + workflow step; zero decisions invented.
- [ ] CI + Docs Audit Sync green at the batch head, verified first-hand.
