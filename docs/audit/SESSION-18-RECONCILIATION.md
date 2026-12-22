# SESSION-18-RECONCILIATION — Documentation & Evidence Reconciliation

> Owner order: "SESSION 18 — Codebase Refactoring, Architecture Compliance, Security
> Hardening & Release Verification". Executed 2026-12-22. Every claim below was
> verified against the live repository/CI state, never assumed.

## 1. Session-17 findings F-06/F-07/F-08 — status at the session-18 baseline

| Finding | Session-17 disposition | Session-18 re-verification at start (`0d5b25d`) | Session-18 refresh |
|---|---|---|---|
| F-06 README CI information (stale workflow IDs; distinguish code-carrying vs doc-only runs) | Closed by `0d5b25d` — latest-run line cites doc-batch run `50966635081` @ `527c09d` WITH the code-carrying run `50965150340` @ `9d498ce` explicitly separated | Verified accurate at session start | README latest-run line refreshed to the session-18 batch (doc-batch run on the docs commit; code-carrying `50977156856` @ `c1c2242` cited with the new counts) — the two-run distinction pattern preserved |
| F-07 Module Completion Matrix (mark session-16 baseline historical; establish current baseline) | Closed by `527c09d` (session-17 update header citing `50965150340` @ `9d498ce`; historical session-14/15/16 baselines labeled) | Verified: header + per-row notes current | Session-18 header note added (Payment detail: reconcile capability now REAL-provider-capable via provider_reference; inventory 31→32; evidence run `50977156856`) — ladder UNCHANGED: 17 CI-VERIFIED / Engagement N/A — POST-MVP / COMPLETE = 0 |
| F-08 PROGRESS wording (outdated test-status descriptions; separate automated CI from owner-side staging/production) | Closed by session-17 rows | Verified: session-17 row closes with observed CI evidence and keeps owner-side work separated | Session-18 row appended in the same discipline (CI evidence = the observed run; owner gates untouched) |

No session-17 documentation defect remained open at the session-18 start; the
session-18 work below does not reopen any of them.

## 2. Reconciliation performed by the session-18 batch

R-1 **EXTERNAL-INTEGRATION-PLAN.md (PayPal §)** — the plan's owner procedure for
reconciliation now reflects the fixed capability: attempts persist
`provider_reference` so `payment:reconcile` status inquiries work for the REAL
PayPal adapter (previously the sweep could not resolve any PayPal attempt). Owner
sandbox/live verification remains owner-side (unchanged tier: MOCK-CONTRACT code +
OWNER-SANDBOX pending).

R-2 **MODULE-COMPLETION-MATRIX.md** — Payment §2 detail: the
"reference recovered from the fake redirect_url 'ref' query parameter — documented,
sandbox-only" NEEDS_REVIEW wording (which predated DEC-006 landing) is superseded:
the durable column exists and InitiatePayment persists it. Migration inventory count
31→32 in the gate-chain citations; gate floors (64 tables / 81 FK / 109 unique)
unchanged and re-verified green on the CI MySQL 8.4 lane.

R-3 **MigrationInventoryTest** — module migration expectation 24→25 (the inventory
grew by the new file; legitimate expectation update, not a weakened assertion —
the new file is additionally covered by the migration gate chain + the reconcile
lanes).

R-4 **PROGRESS.md / MEMORY.md / audit README index / SDD_LEDGER change log** —
session-18 rows/entries added with the observed evidence (§3). Historical rows
untouched.

R-5 **MEMORY.md session-18 traps** — recorded: (a) the CI4 shared-renderer saveData
pollution mechanics (and that TestResponse has NO getStatusCode/getBody getters —
`__call` proxies to DOMParser and returns NULL, so debug output silently prints
empty; use assertStatus/assertSee instead); (b) plain `vendor/bin/phpunit` runs ALL
testsuites in ONE process — the canonical local full-suite invocation — while CI
runs them as two invocations with the DB deleted between: an isolation defect can
be invisible to CI yet fail locally, so the single-process run is a required local
check; (c) PHP re-provision from cached debs needed after sandbox recycle
(`/home/z/my-project/scripts/provision_php.sh`); (d) reconcile fixtures must be
stamped older than RECONCILE_WINDOW_SECONDS or the scan sees nothing.

## 3. Session-18 evidence (observed, not projected)

- Code commits: `4712c66` (fix(test): D-1 + D-3) and `c1c2242` (feat(payment): D-2
  + migration + tests). Pushed to main.
- **CI run `50977156856` @ `c1c2242` — `success` (job "PHP 8.4 / CI4 4.7", 2026-12-22,
  MySQL 8.4 service container), step-verified from the job logs:**
  - migration gate inventory **32 files / 18 namespaces PASSED**; pre PASSED (clean DB);
    `migrate --all` ran the new 2026-12-22-050000 migration; post PASSED — **64 tables /
    81 FK / 109 unique; history 32/32 == inventory; migrate:status no pending**;
  - main suite **OK (1192 tests, 4967 assertions)** (session-17 baseline 1186/4933);
  - Security testsuite **OK (229 tests, 706 assertions)** (was 228/701);
  - composer audit exit status 0 (recorded; triage owner decision);
  - vite build green.
- Local (PHP 8.4.28, SQLite lane): combined single-process `vendor/bin/phpunit` (both
  suites, one process — the invocation CI cannot see) **OK 1421 tests / 5672
  assertions** after the fixes (before: FAILURES — 1); `--testsuite Tests` 1192/4966;
  `--testsuite Security` 229/706; local migration gate chain (disposable SQLite) 32/32
  history==inventory, post PASSED; `composer audit --locked` exit 0 (no advisories);
  `npm run build` green; `php -l` clean on every changed file; `git diff --check` clean.

## 4. Integrity statements

- No owner-side gate was marked complete. W1/W2/W3/W4/W6, WAV-01 and
  DEC-IDR-PAYMENT-ROUTE remain OPEN owner decisions; DEC-008..014 unchanged;
  the evidence-tier vocabulary (CI-GREEN / MOCK-CONTRACT / OWNER-SANDBOX /
  STAGING-VERIFIED / OWNER-PRODUCTION / OWNER-VERIFIED / COMPLETE) is applied
  unchanged.
- No historical session row, run citation, or failure record was rewritten; the
  session-17 intermediate red runs remain in the Actions history as recorded.
- Owner actions are preserved (not invented) in §6 of the evidence ledger.
