# FIN-CP02 — Credentialless Financial Closure — Audit Report

- **Checkpoint:** FIN-CP02 (spec v1.0, 2026-12-25)
- **Audited baseline:** `main @ 649adc5` (spec baseline) → audit lineage through `329dcfe` (docs + audit-test batches only; **zero migration/source-path changes** — `git diff --name-only 649adc5..329dcfe` touches `docs/` + `tests/` only)
- **Method:** reverse-engineering audit (three-domain deep trace + first-hand verification of every consequential claim), independent reconciliation oracle, failure-injection evidence mapping, security review, schema property audit, scale & measurement lane, all executable evidence via GitHub Actions (MySQL 8.4 service) per the credentialless execution gates.
- **Status transition:** `SPEC_READY / PLAN_READY / AUDIT_NOT_STARTED` → **`CREDENTIALLESS_READY` (agent-side scope) + `PRODUCTION_GAPS_DEFERRED` (owner-side list, §10)**. Mock-contract PASS does not prove live PayPal / bank payout / production configuration success — the two categories are kept strictly separate.

---

## 1. Credentialless execution gates — evidence

All runs on `aqrorder-spec/fontmarket`, GitHub Actions, MySQL 8.4 service, PHP 8.4:

| Gate | Evidence |
|---|---|
| migrations:gate inventory / pre / post | run `51785586016` @ `329dcfe` — all three PASSED (72-table manifest, constraints met, history == inventory) |
| Tests suite | run `51785586016` — 1699 tests / 7921 assertions, 35 skipped (env-gated MySQL lanes — skips are never reported as MySQL evidence) |
| Security suite | run `51785586016` — OK 258 / 828 |
| **MysqlConcurrency suite** | run `51785586016` — **OK 35 tests / 2250 assertions (executed, not skipped**; includes the 5 new FIN-CP02 scale tests) |
| Schema Contract Matrix (re-run on current lineage) | run `51784007481` @ `e070b7f` — MySQL 8.4 contract + MariaDB 11.4 contract + **cross-engine parity all SUCCESS** (migration set byte-identical 649adc5→329dcfe) |
| Composer audit | run `51785586016` — record-only step, exit 0, no advisories; recorded separately from the CI conclusion per §7 rules |
| npm install + build | run `51785586016` — ok, 0 vulnerabilities |
| Batch trail | `d351848` (REA map; CI `51782750961` GREEN) → `e070b7f` (REC oracle; CI `51783673271` GREEN) → `a518525` (scale lane v1; CI `51784472479` FAILED — diagnosed) → `329dcfe` (CI-feedback fix; CI `51785586016` GREEN) |

CI-feedback honesty note: the first scale-lane push failed (the S-profile asserted an index-selection fact that the optimizer legitimately declined at S1 scale, and one count query used a wrong column name); the failure is kept as history with the diagnosis in the fix commit — the same discipline every prior wave used.

## 2. Invariant verdicts (FIN-INV-01..12)

Full evidence table in [REA-MAP.md](./REA-MAP.md) §8. Summary:

| ID | Verdict |
|---|---|
| FIN-INV-01 | HOLDS — 3-state commit + attempt-row lock; verified-row/identity guards; late capture never falsely settles |
| FIN-INV-02 | HOLDS — `(provider, provider_event_id)` UNIQUE + re-read; finalizer terminal no-op; ONE outbox event per operation; movement-replay pre-check |
| FIN-INV-03 | HOLDS — provider-namespaced composite uniques; amount is never identity |
| FIN-INV-04 | **DESIGN_DIVERGENCE (F14)** — the ledger is a T-account model; the literal global per-transaction debit==credit reading does not hold BY DESIGN; the real conservation laws (buyer-cash equation; Σcredits−Σdebits == Σpayable_credits − outstanding_subsidy) are now ORACLE-ASSERTED **and seam-guarded** (F03 CLOSED 2026-12-25: LedgerBatchConservation rejects unbalanced batches at appendTransaction — the guard encodes the documented law, boundary recorded); **POLICY_DECISION_REQUIRED (F14 stays owner-side)** |
| FIN-INV-05 | HOLDS — account_key / source_key / payout_request_id UNIQUE + fail-loud translation |
| FIN-INV-06 | **HOLDS (remediated 2026-12-25 — F01 CLOSED by FIN-CP02-F01-REM: the seam projects the stored coupon_snapshot decoded; REC-11 holds over the production seam)** — was guard-unreachable in production; now the funding-source HOLD guards fire over the real seam |
| FIN-INV-07 | HOLDS — cumulative cap inside the locked reservation; cap re-asserted globally by the REC oracle |
| FIN-INV-08 | HOLDS — pure key derivation; lease + NULL-token strict fencing; ambiguous → durable manual case |
| FIN-INV-09 | HOLDS — available = payable − active reservations under the creator-account row lock (re-measured under 5/20/50-worker contention) |
| FIN-INV-10 | **HOLDS (remediated 2026-12-25 — F02+F05 CLOSED): outbox append atomic everywhere + idempotent consumers; subscriber failures PROPAGATE to the drain's bounded retry (at-least-once execution, terminal 'failed' + last_error visible, manual replay surface real); the settlement audit row commits INSIDE the booking boundary** |
| FIN-INV-11 | **HOLDS (remediated 2026-12-25 — F04 CLOSED): gated at every upstream boundary + the refund lane AND now re-asserted at the settlement/payout lanes (fail-closed audited holds/typed refusals before any side effect)** |
| FIN-INV-12 | HOLDS — late-recovery table, no false terminal; unresolved statuses never guessed (REC-12) |

## 3. Independent reconciliation oracle (Task 2)

`tests/integration/Modules/Finance/FinancialReconciliationInvariantTest.php` — REC-01..REC-12 all proven on the REAL migrated schema with expectations computed by a TEST-SIDE oracle (no production arithmetic in expectations):

- REC-01 plain order: ledger settlement == captured total (payable == T).
- REC-02 platform-funded coupon: subsidy expense booked (`promotion_expense` debit D).
- REC-03 multi-creator: exact minor-unit allocation (payable per creator == own gross).
- REC-04 full refund: full cumulative reversal — creators net 0, subsidy net 0, buyer-cash equation holds.
- REC-05 partial refunds [10,20,30]: partition-equivalent to a single [60] event — identical final allocation/ledger totals.
- REC-06 out-of-order delivery converges to the in-order totals.
- REC-07 duplicate refund event: committed no-op, zero new booking.
- REC-08 duplicate settlement event: committed no-op.
- REC-09 unsupported currency (EUR): held, zero anchor/ledger side effects.
- REC-10 missing/invalid currency: fail closed.
- REC-11 unknown coupon funding: **documents F01** — over the production seam the guard cannot fire (settles under platform policy); with the snapshot field present the guard fires correctly (HOLD, zero ledger). The production-seam assertion MUST be flipped to the held-expectation by the F01 remediation batch. **[2026-12-25: flipped by FIN-CP02-F01-REM — the seam now HOLDS with zero ledger movement.]**
- REC-12 unresolved cases never falsely settle (non-paid orders, cancelled orders, held adjustments — no ledger movement).
- Plus the T-account conservation law asserted globally in every booking scenario, and the F14 design-posture test (living evidence).

## 4. Findings ledger (F01..F14) — disposition

Full detail with file:line evidence in [REA-MAP.md](./REA-MAP.md) §9. Disposition summary:

| ID | Sev | Disposition |
|---|---|---|
| F01 coupon_snapshot omitted → funding guards dead in production | P1 | **CLOSED 2026-12-25 — FIN-CP02-F01-REM batch** (plan docs/plans/2026-12-25-fin-cp02-f01-coupon-snapshot-projection-remediation.md: the projection now emits the stored coupon_snapshot DECODED, REC-11 flipped to the held-expectation, projection coverage added; guards/schema untouched) |
| F02 finance subscribers swallow Throwable → no auto-retry | P2 | **CLOSED 2026-12-25 — FIN-CP02-F02-REM batch** (plan docs/plans/2026-12-25-fin-cp02-f02-subscriber-failure-semantics-remediation.md: invokable subscriber classes propagate failures to the post-commit OutboxProcessor's bounded retry — 5 attempts, 2^attempts backoff, terminal 'failed' + last_error; manual replay via spark finance:replay-settlement; **PD-01 resolved agent-side** under the owner's auto-remediation authorization; CI 51807392625 GREEN after the provider-shape feedback fix) |
| F03 no runtime Σdebit==Σcredit guard | P2 | **CLOSED 2026-12-25 — FIN-CP02-F03-REM batch** (plan docs/plans/2026-12-25-fin-cp02-f03-conservation-guard-remediation.md: `Domain\Services\LedgerBatchConservation` guards `appendTransaction` with the DOCUMENTED T-account conservation law — the necessary condition per batch; dropped mirror legs / spurious uncancelled legs / cross-currency batches rejected at the seam before any write; mis-sized payable/subsidy stays oracle-side (documented boundary, plan §7); the guard ENCODES the F14 design, it does not decide it; CI 51809825827 + feedback-fix 51811074003 GREEN) |
| F04 currency whitelist not re-asserted at settlement/payout | P3 | **CLOSED 2026-12-25 — FIN-CP02-F04+F05-REM batch** (plan docs/plans/2026-12-25-fin-cp02-f04-f05-settlement-lane-hardening-remediation.md: settlement holds fail-closed with an audited 'finance.settlement_held_currency_invalid' + canonicalization; RequestPayout asserts BEFORE any side effect (no second account bucket for differently-cased input); ProcessPayout re-asserts the stored row fail-closed; CI 51808894038 GREEN) |
| F05 settlement audit row outside the ledger commit | P3 | **CLOSED 2026-12-25 — FIN-CP02-F04+F05-REM batch** (the settlement booking — accounts, entries, ledger append, audit row — commits inside ONE AtomicTransaction boundary; an audit-write failure rolls the whole settlement back incl. the lazily-created account rows — the refund/payout lane symmetry restored; CI 51808894038 GREEN) |
| F06 refund-resolution CLI actor self-asserted (no in-code permission gate) | P3 | **CLOSED 2026-12-25 — FIN-CP02-F06+F07-REM batch, the policy decision resolved ENFORCED under the owner's auto-remediation authorization** (plan docs/plans/2026-12-25-fin-cp02-f06-f07-authorization-evidence-remediation.md: `ActorContextFactory::forUserId` resolves the operator against the real RBAC directory; the use case requires finance.refunds.process — unknown/unprivileged operators get an audited refusal 'payment.manual_resolution_refused_unauthorized' + a typed exception, zero state movement; LatePaymentRecoveryCommand's --by note-annotator recorded as an owner-side follow-up; CI 51811074003 GREEN) |
| F07 authenticated-unauthorized route denial not HTTP-proven | P3 | **CLOSED 2026-12-25 — FIN-CP02-F06+F07-REM batch** (authenticated buyer + creator HTTP requests to /admin/finance assert the 403 denied state — 'Permission denied', no ledger data rendered; audit §6 check 1 caveat closed; CI 51811074003 GREEN) |
| F08 ADR-0029 webhook bound-check wording drift | P3 | **CLOSED 2026-12-26 — FIN-CP02-F08-F10-REM batch** (plan docs/plans/2026-12-26-fin-cp02-f08-f10-adr-wording-reconcile-exit-code-remediation.md: ADR-0029 Decisions 3 & 4 amended with dated correction notes — the cumulative-refund bound lives in `ProcessRefund` alone (`refundedTotalMinorFor`'s sole production caller; the webhook lane never opens a NEW reservation); the webhook refund lane contains no bound check at all — the finalizer's exact-identity agreement is the lane's guard; the invariant already held, the docs now match the code; CI 51813770857 GREEN) |
| F09 SettlePaymentSucceeded off-AtomicTransaction (documented exception) | P3 | Accepted posture, recorded |
| F10 reconcile-refunds CLI exit 0 with manual-review backlog | P3 | **CLOSED 2026-12-26 — FIN-CP02-F08-F10-REM batch, the ops decision resolved agent-side** (a manual-review backlog is operator attention, not success: `ReconcileRefundsExitCode` resolves 0 CLEAN — clean scan + EMPTY durable worklist, the only success / 1 SCAN_FAILURE — the pre-existing semantics, precedence over the backlog / 2 MANUAL_REVIEW_BACKLOG — the F10 correction; the command keys summary color + exit on the durable `listOpen` worklist; CI 51813770857 GREEN) |
| F11 schema report drift + gate-command comment drift | P3 | **CLOSED in this audit** (VALIDATION-REPORT.md regenerated; comment drift remains cosmetic) |
| F12 webhook payment-lane lock-order asymmetry | Obs | Documented (no hazard found) |
| F13 ProcessRefund has no production surface yet | Obs | Scope posture |
| F14 T-account ledger design divergence | P2 | **POLICY_DECISION_REQUIRED** (accept documented T-model vs globally-balanced chart of accounts) |

Per §2.2 of the spec, NO source code was changed by this audit — remediation batches get their own spec + TDD plan + review.

## 5. Failure injection matrix (§4.3) — evidence mapping

| Failure | Required behavior | Evidence |
|---|---|---|
| Provider timeout after request | same operation identity, no new refund op | `RetryRefundOperationTest`, MySQL R6 (same-key replay → same movement) |
| DB failure before commit | full rollback per transaction contract | `InitiatePaymentAtomicityTest`, `RefundAllocationAnchorTest` (ledger-failure rollback) |
| Audit insert failure | no atomicity violation | `RefundAllocationAnchorTest` (throwing audit double → boundary rollback) |
| Outbox insert failure | event never counted persisted | `ProcessPayoutSerializationTest` (ThrowingOutbox → zero persisted rows) |
| Duplicate webhook | idempotent | `WebhookRouteTest` redelivery, MySQL R10, + the 20-worker replay profile (below) |
| Contradictory refund verdict | committed terminal never overwritten | `ResolveRefundManually` terminal-conflict tests, `RefundRecoveryVerdict` |
| Expired lease | reclaim with fresh fencing token | `RefundInitialLeaseConcurrencyTest`, retry R-lanes |
| Stale worker | cannot touch newer claim | `RetryClaimStale` lanes (unit + MySQL) |
| Unknown transfer status | manual-review queue, no guess | `RefundRecoveryLifecycleTest`, MySQL R8 |
| Duplicate payout request | never double-reserve | `PayoutConcurrencyTest` P1 + the 5/20/50-worker profiles (below) |
| Unauthorized manual resolution | rejected + audited | **PARTIAL — F06**: evidence mandatory + audited; the operator id is a self-asserted CLI parameter (no in-code permission gate) |

## 6. Security checks (§4.4) — verdicts

1. Finance routes authorization: **HOLDS** (route filters + `finance.*` permission gates; guest/IDOR/buyer-denial feature-proven — with F07's authenticated-HTTP caveat).
2. Creator isolation (no cross-creator payout/ledger reads): **HOLDS** (creator id from the actor context only; IDOR negative test).
3. Manual recovery requires actor + evidence: **PARTIAL (F06)** — evidence enforced, actor authenticity procedural on the CLI surface.
4. Webhook invalid signature rejected: **HOLDS** (401 + forensics row with redacted payload + zero state change).
5. Provider identity never from user input: **HOLDS** — provider is the route segment resolved against configured adapters (404 for unknown), event content authenticated by signature verification.
6. Secrets/tokens/payloads/presigned URLs never leak to logs/audit: **HOLDS** (context scrub pattern, webhook `redactBody()` whitelist, presigned-URL redaction migration; scan of all money-path `log_message` calls found ids/refs only).

## 7. Schema & migration audit (Task 4) — summary

- 38 migrations, PK/FK/unique/index/nullability/defaults audited for the financial set (Finance 4, Payment 7, Promotion 1, Order 2, Checkout 3): money columns `INT UNSIGNED` minor units + `CHAR(3)` currency; PKs `BIGINT UNSIGNED` AI; FKs RESTRICT; every migration carries a `down()`; forward preflights fail loudly; **no CHECK constraints by documented design** (recorded; MySQL 8.4 does not enforce them anyway).
- Property contract (HTTP → validator → DTO → repo → model → migration) verified for the identity/money columns: `amount_minor`, `currency`, `provider`, `provider_reference`, `refund_ref`, `provider_refund_id`, `provider_txn_id`, `source_key`, `account_key`, creator/user ids, lease token/expiry/retry metadata, reservation/settlement statuses — models' allowedFields/casts match the migrations; repository writers write derived anchors (`account_key`, `source_key`).
- **Schema report drift CLOSED:** `VALIDATION-REPORT.md` regenerated (v2.0) from the current manifest (38 fingerprints / 72 tables / 61 module tables / 596 columns / 58 unique / 97 FK / 61 PK / 50 query-index / known_gaps none @ source_commit `b1d2232`) + the matrix re-run on the current lineage (run `51784007481`: MySQL 8.4 ✅, MariaDB 11.4 ✅, parity ✅).
- PK/FK audit discipline (user instruction): every FK target type/signedness matched (the ADR-0028-era `BIGINT vs INT` class had no new instance — the `creator_applications.decided_by` and `asset_upload_sessions.asset_version_id` corrections hold).

## 8. Scale & measurement records (Task 5)

`tests/mysql-concurrency/FinancialScaleMeasurementTest.php` — fixed-seed datasets, disposable CI MySQL 8.4.13, all numbers from run `51785586016` (CI log lines `[FIN-CP02-scale]`):

**S-profiles — production `netMinorForCreator` payable read (15 samples each):**

| Profile | Ledger entries | p50 | p95 | p99 | Throughput (est.) | Plan (entries table) |
|---|---|---|---|---|---|---|
| S1 | 1,000 | 451 µs | 474 µs | 474 µs | ~2,215 qps | rows 1000, key — (scan choice at this scale; possible_keys ledger_account_id) |
| S2 | 10,000 | 6.53 ms | 6.60 ms | 6.60 ms | ~153 qps | rows 5500, key `ledger_account_id` |
| S3 | 100,000 | 66.4 ms | 67.6 ms | 67.6 ms | ~15 qps | rows 55,500, key `ledger_account_id` |

Honest reading notes: (a) the S3 profile concentrates 100k entries on a SINGLE creator account — production accounts hold per-creator volume, so this is a worst-case concentrated profile, not a projection; (b) at S1 the optimizer legitimately chose a scan over the index (recorded, not asserted — no SLO invented per §6); (c) the aggregation cost is linear in the account's entry count — if the owner ever wants O(1) payables at this scale, a running-balance column is a policy decision, not an audit finding.

**Concurrency profiles (payout reservation on one (creator, USD) anchor; wall-clock per worker incl. CI4 boot):**

| Profile | Workers | Accepted | Reserved vs payable | p50 | p95 | p99 |
|---|---|---|---|---|---|---|
| 5w | 5 | 5/5 | 500 == 500 | 357 ms | 407 ms | 407 ms |
| 20w | 20 | 20/20 | 2000 == 2000 | 1080 ms | 1532 ms | 1532 ms |
| 50w | 50 | 50/50 | 5000 == 5000 | 2394 ms | 3500 ms | 3600 ms |

Over-reservation never occurred at any profile (Σ active reservations == payable in all runs; the serialized availability boundary holds under 50-way contention).

**Duplicate-webhook replay (20 workers, same event id):** exactly 1 processed + 19 duplicates (this run's split — the label split is timing-dependent by design: a resumed duplicate racing the winner answers processed-with-disposition-only; the INVARIANT is the side-effect set below, which the lane asserts); exactly one webhook row / one verified transaction / one markPaid history / order paid once; wall p50 932 ms / p95 1385 ms / p99 1385 ms. [2026-12-25 addendum, CI-feedback run 51790961103: the 1/19 split is recorded measurement, never an asserted SLO — the lane now asserts the effect counts and records the observed split.]

**Not measured in this lane (recorded, never guessed):** peak worker memory, deadlock counters, lock-wait-time internals, outbox/reconciliation backlog under load. Thresholds: none set — owner decision after review, per §6.

## 9. Scope discrepancies (§1.2 — unchanged, owner-side)

- Affiliate/referral: PRD v2.2 places them in Post-MVP → `POST_MVP_SCOPE`.
- Escrow/service marketplace: no PRD/module definition → `SCOPE_UNCONFIRMED`.
- Milestone/split settlement: no PRD/module definition → `SCOPE_UNCONFIRMED`.
- No escrow/milestone/affiliate behavior was audited or claimed.

**Policy decisions required:** ~~PD-01 (finance event-failure retry posture — F02)~~ **RESOLVED agent-side 2026-12-25 by FIN-CP02-F02-REM under the owner's auto-remediation authorization** (bounded auto-retry via the outbox drain — thresholds stay NotificationRules constants for owner re-tuning); PD-02 (fee/tax couponed-refund formula — DEC-010 HOLD interim), PD-03 (commission-rule dormancy), PD-04 (F14 T-account ledger model acceptance) REMAIN owner-side.

## 10. PRODUCTION_GAPS_DEFERRED (owner-side — never implied by this audit's greens)

1. Live PayPal capture/refund behavior (the HTTP lanes are loopback/scripted transport — MOCK protocol evidence only).
2. Real bank payout execution (payouts are fake/manual outcome only).
3. AWS S3 live behavior (ADR-0037 closed the consistency code; live verification is owner-side).
4. Production database migration execution and production secret management.
5. Staging load test + quarterly backup-restore rehearsal + WAV-01 sign-off (docs/runbooks/WAV-01-HANDOFF.md).
6. Thresholds/SLOs for the §8 measurements; peak-memory/deadlock/backlog instrumentation if desired.
7. ~~F01 remediation approval~~ (CLOSED 2026-12-25 by FIN-CP02-F01-REM) + F14 design decision (owner-side).

## 11. Conclusion

Every internal-control check that is in scope and testable WITHOUT account credentials has been executed and is green: the financial invariants hold (with the two documented divergences F01/F14 owned by findings, not silently passed), the independent oracle reconciles the ledger exactly, duplicates cannot double-book, concurrency cannot over-reserve or over-refund, the schema contract matrix is verified on both engines at the current lineage, and the full credentialless gate chain is green in CI.

**`CREDENTIALLESS_READY` is therefore declared for the agent-side scope, with the eleven findings/observations and four policy decisions delivered for owner disposition. This status explicitly does NOT certify production payment, payout, or infrastructure behavior — those remain `PRODUCTION_GAPS_DEFERRED`.**

**Remediation addendum (2026-12-25, later same day):** the owner authorized the automatic remediation of F02–F07 (`lanjut auto F02–F07`). All six findings are now **CLOSED** by their own superpowers-pipeline batches (spec + TDD plan + CI evidence): F01 (51792180116), F02 (51807392625), F04+F05 (51808894038), F03 (51809825827 + the boundary-correction feedback fix), F06+F07 (carried by 51811074003). PD-01 is resolved agent-side (bounded auto-retry); F06's procedural-vs-enforced decision was resolved ENFORCED. The FIN-INV-06/10/11 verdicts now read HOLDS (remediated). REMAINING owner-side: F14 + PD-02/PD-03/PD-04, and the PRODUCTION_GAPS_DEFERRED list — never implied by these greens.

**Remediation addendum (2026-12-26):** the owner's `lanjut disposisi F08/F10 (kecil)` instruction resolved the two remaining minor dispositions agent-side — F08 and F10 are now **CLOSED** by the FIN-CP02-F08-F10-REM batch (ADR-0029 Decisions 3 & 4 amended to match the code; the reconcile-refunds exit code distinguishes the manual-review backlog — 0 clean / 1 scan-failure / 2 backlog; CI 51813770857 GREEN first pass). The owner-side remainder is now F14 + PD-02/PD-03/PD-04 and the PRODUCTION_GAPS_DEFERRED list only.
