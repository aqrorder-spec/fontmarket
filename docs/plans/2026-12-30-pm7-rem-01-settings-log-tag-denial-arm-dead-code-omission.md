# PM7-REM-01 — Settings remediation: the outage log tag, the denial catch arm, the dead code, the omission semantics, the two unpinned lane families

**Date:** 2026-12-30 · **Source:** PM-AUD-07 §5 (docs/audit/PER-MODULE/PM-AUD-07-SETTINGS.md — row 28, the series' closing installment) · **Work order:** the user's "audit + remediasi Settings (baris 28)".
**Baseline:** `181a245` (the PM-AUD-07 audit head; CI GREEN on the code-identical `4254ec3` matrix per the PM6 closure addendum).
**Batch posture:** ZERO migration paths (the module ships none; the vendor table is untouched — PM7-SET-05 stays owner-side OPEN). The PK/FK posture is untouched. HARN-01..08 frozen; no credentials. Local RED-first mandate: every RED observed on this box before any push (the surviving instrument set: PHP 8.4.1 + the intl polyfill + the SQLite harness; the MySQL binary is gone — engine-side evidence stays CI-side).

## Tasks

| # | Finding | Task | Acceptance (observed locally first) |
| --- | --- | --- | --- |
| 1 | PM7-SET-01 (P4 → **WITHDRAWN IN FLIGHT**) | The tag was NEVER corrupted — the earlier "observation" was a DISPLAY artifact (the Bash output channel eats `[m`-class bracket sequences at display time; the byte-level verification — the python membership check TRUE + the Read tool + the runtime string lengths — proved the source literal was ALWAYS the well-formed `'[maintenance] settings read failed; …'`). NO production change. | The original lane failed on my own malformed expected string (a bogus leading `]` before the `-->`); the corrected assertion passes with ZERO production change — the lane stays as the permanent pin of the outage log tag. |
| 2 | PM7-SET-02 (P4, code-read) | `SettingsController::update()` gains the `AuthorizationDeniedException` catch arm (the FinanceController::renderDeniedRedirect recipe: 403 + redirect + flash) | P4 rider, NO dedicated lane — the mid-request skew window is closed by the per-request context snapshot (the filter injects BOTH seams from one snapshot, so the pre-check and the service gate agree within a request); the arm is sibling parity per the PM6-PAY-03 precedent (that arm rode the batch without a lane). Recorded in Deviations. |
| 3 | PM7-SET-03 (P4, code-read) | Delete the dead private `SettingsController::actorId()` + the unused `VendorSettingStore` import in `SettingsServiceTest` | Deletions; the full-suite regression run is the acceptance (behavior unchanged by construction). |
| 4 | PM7-SET-04 (P4, PROVEN) | `SettingsController::update()`: skip catalog keys ABSENT from the POST (the checkbox keeps its implied presence) — an off-contract omission becomes a no-op, never a silent reset; the explicit-empty → off semantic is unchanged | RED: a feature lane staging the fee 12.5 then POSTing the full valid payload WITHOUT `platformFeePercent` — asserts the fee is STILL 12.5 after the POST (fails today: NULL, the probe-3 observation). GREEN after. A pin lane for the explicit-empty → off semantic (the real form's box) rides the same file. |
| 5 | PM7-SET-06a (P4, QA) | `SettingsStoreResolutionTest`: pin the guarded seam's resolution — with the vendor helper present (the phpunit/CI runtime), `SettingsServices::settingStore()` must resolve `VendorSettingStore` (a silent future flip to the non-persistent fallback is the failure this lane exists to catch) | GREEN coverage lane (probe-verified behavior; the lane freezes it). |
| 6 | PM7-SET-06b (P4, QA) | Two lanes in `SettingsDatabasePersistenceTest`: `maintenanceMode` (bool false/true) + `activePaymentProviders` (array) round-trip through the REAL DatabaseHandler with fresh-instance read-back | GREEN coverage lanes (probe 5 verified the semantics; the lanes pin them against vendor major-version drift). |

## Execution order

RED (Tasks 1 + 4 lanes, observed RED locally) → fixes + deletions (Tasks 1-4) → the two coverage families (Tasks 5-6) → the targeted runs → the full-suite regression (Tests + Security; MysqlConcurrency evidence CI-side) → push (RED and GREEN commits per the series pattern) → CI verification → closure (PM-AUD-07 §6/§7 + master inventory §10.14 + PROGRESS/SDD/MEMORY rows).

## Deviations (pre-recorded honestly)

- Task 2 rides without a dedicated lane (the in-request skew is closed by design; the PM6-PAY-03 precedent). 
- Tasks 5/6 are coverage pins, not RED-first TDD (their behavior was probe-verified green in the audit; a RED would require mutating production code).
- The instrument set: engine-side (MySQL) evidence is CI-side this batch; the local SQLite harness carries the RED/GREEN observations.
