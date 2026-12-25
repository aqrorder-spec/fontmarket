# FIN-CP02 — REA Map (Task 1 Deliverable)

- **Checkpoint:** FIN-CP02 — Credentialless Financial Closure
- **Baseline:** `main @ 649adc533cfbcfc6c0ec936974debc3fd6a9e1f7` (local == origin/main, clean tree, verified before audit start)
- **Document version:** 1.0 (REA) — 2026-12-25
- **Execution model:** static REA + code-level invariant verification executed locally (read-only; no source changes per §2.2 Non-goals); executable gates (migration gates, Tests/Security/MysqlConcurrency suites, composer audit, vite build) run on CI on push — the local sandbox of this session carries no PHP runtime, so CI is the credentialless execution-gate evidence tier, exactly the batch-completion push rule the project already uses.
- **Method:** three parallel deep traces (Payment module; money path Cart→Promotion→Checkout→Order→Finance→Payout; outbox/audit/security/test inventory), followed by first-hand re-verification of every consequential claim by the lead auditor. Line references below were re-checked at `649adc5`.

---

## 1. Module inventory (financial scope)

18 modules confirmed from source tree (`modules/`): Admin, Analytics, Asset, Cart, Catalog, Checkout, Creator, Delivery, Engagement, Finance, Identity, License, Notification, Order, Payment, Promotion, Search, Settings.

Financial responsibility mapping per §2.3: Cart (value/price inputs), Promotion (coupon eligibility/reservation/funding snapshot), Checkout (quote/initiation/intent), Order (immutable snapshot + transitions), Payment (initiation/capture/webhook/refund/recovery), Finance (ledger/commission/payable/refund allocation/payout), Creator (identity + payout profile authorization), Notification (outbox + event processing), Admin (finance access, manual resolution, audit).

## 2. Purchase and settlement flow (verified trace)

```
Cart (price-free by design — live Catalog seam is the price truth)
  └─ CartReadQuery.php:80-143 (unit price = option.priceOverrideMinor ?? product.price_amount_minor)
Promotion (eligibility EvaluateCoupon.php:42-93; claim = row lock + LOCKING counts
  RecordCouponRedemption.php:45-88 inside the confirm txn; funding exists ONLY in JSON snapshots)
Checkout ConfirmCheckout.php:160-388 (LIVE re-pricing; currency whitelist InitiateCheckout.php:111-113;
  idempotency key = the session's OWN initiation key → one session = one order = one attempt;
  AtomicTransaction::run at :335-378 wraps conditional confirm + coupon claim + outbox)
Order PlaceOrder.php:121-159 (AtomicTransaction; currency assertSupported :211; coupon_snapshot written once :107-109)
Payment InitiatePayment.php (two-phase; provider createPayment OUTSIDE every txn :204;
  attempt UNIQUE idempotency_key = the session key; single-winner recordSession)
  └─ capture/webhook → SettlePaymentSucceeded.php (attempt-row FOR UPDATE :119; hand-rolled
     three-valued commit :107-338 — the one money command NOT on AtomicTransaction::run;
     order markPaid inside; late capture → payment_late_recoveries, no markPaid)
  └─ canonical settlement → order.paid outbox (OrderPaid inside markPaid txn)
Finance RecordOrderSettlement.php:79-228 (accounts platform:{currency} / creator:{id}:{currency};
  creator: credit gross_sales G / debit platform_fee F; platform: debit G / credit F /
  credit creator_payable G−F; platform subsidy leg: debit promotion_expense D (F-03);
  appendTransaction writes ledger_transactions.source_key + entries in ONE transStart)
```

**Key physical anchors (verified):** `payment_attempts.idempotency_key` UNIQUE; `payment_transactions` UNIQUE `(attempt_id)` + `(provider, provider_txn_id)`; `payment_webhook_events` UNIQUE `(provider, provider_event_id)`; `ledger_accounts.account_key` UNIQUE; `ledger_transactions.source_key` nullable UNIQUE (`{kind}:{order_id|refund_ref|payout_ref}`); `payout_transactions` UNIQUE `payout_request_id`; `finance_refund_allocations` UNIQUE `order_id`; `finance_refund_allocation_creators` UNIQUE `(allocation_id, creator_id)`.

## 3. Refund and recovery flow (verified trace)

```
ProcessRefund.php:199-254 (reservation AtomicTransaction; F-04 anchor lock = payment_transactions
  row :203; cumulative cap refundedTotalMinorFor (non-rejected) :215-220; refundRef RF- + OpaqueId :178;
  write-once first_provider_request_at; initial lease token; provider refund() OUTSIDE :263-271)
  ├─ stable provider key 'refund-' . refundRef (RefundGatewayRequest.php:48-55, pure derivation)
  ├─ transport failure → releaseLeaseIfOwned CAS; reservation stays OPEN (never timeout-rejected)
  └─ finalizer FinalizeRefundOperation.php:126-353 (ONE boundary; F-04 lock order
     txn-row :132 → webhook-row :144 → refund-row :153; idempotent no-op first :165-181;
     exact identity agreement :186-214; NULL-token strict fencing :223-227; guarded transition
     :231-236; ONE order mutation :255-268; ONE outbox event :274-291; audit + lease + state
     in the same commit)
ProcessWebhook.php:697-803 (refund lane: movement replay pre-check findByProviderRefundId :726
  BEFORE the correlation ladder :748-767; resource lookup OUTSIDE any txn :618; unmatched arm
  atomic :853-918 — disposition + payment.refund_unmatched audit together)
RetryRefundOperation.php (claim AtomicTransaction F-04 :436→:442; lease TTL 15 min :84;
  RefundRetryPolicy 45−5=40 days :44-47/:105-114; movement-known → GET-only recovery;
  window-expired/unknown → refund_recovery_cases durable manual case; identity refusal
  resource.refundId !== row.providerRefundId :315-329, custom_id === refundRef :331-347)
ReconcileRefunds.php → delegates each open row to RetryRefundOperation (shared implementation)
ResolveRefundManually.php:126-296 (lock order txn→refund→case; zero provider calls;
  resolveIfOpen CAS; RefundRecoveryVerdict.assertCaseAgreesWithTerminalRefund :62-73;
  evidence MANDATORY :98-102; conflicting verdict → typed refusal)
```

**Late/unknown outcomes (FIN-INV-12):** `payment_late_recoveries` (UNIQUE `(provider, provider_txn_id)` + `attempt_id`) — a late verified capture for an already-terminal order NEVER falsely settles (SettlePaymentSucceeded.php:368-393, no markPaid); resolution is a one-way `open→resolved` CAS with note+operator (ResolveLateRecovery.php:42-66).

## 4. Payout flow (verified trace)

```
RequestPayout.php:76-181 (permission-or-ownership :83-86; F-05 serialized boundary:
  creator ledger-account row locked FIRST :130-131; available = payable − activeReservedMinorFor
  (status IN requested,approved) INSIDE the lock :145-150; insert + PayoutRequested outbox + audit)
ApprovePayout.php:41-89 (finance.payouts.approve; conditional CAS update)
ProcessPayout.php:90-240 (lock order: creator account FIRST :114-134 then payout row; post-lock
  re-validation PayoutOverdrawn :144-160; payout_transactions UNIQUE backstop; ledger posting
  creator debit payout A / platform credit payout A :174-194; conditional processed write;
  PayoutCompleted outbox INSIDE the boundary — FIN-003)
ReconcilePayouts.php:46-98 (sent-transfer scan → payout_reconciliation_items pending→matched|mismatched)
```

## 5. Outbox / event bridge (verified trace)

- `DatabaseOutbox.append()` (Notification/Infrastructure/Outbox/DatabaseOutbox.php:43-64) rides the caller's open transaction — event rolls back with business writes (FIN-003 discipline proven at every money command).
- `OutboxProcessor` (Application/OutboxProcessor.php:52-104): atomic conditional-UPDATE claim (72-99) with 300 s lease; lost claim SKIPS; backoff 2^n, max 5 attempts → terminal `failed`. At-least-once delivery; consumers idempotent by `source_key`/anchors.
- Finance subscriptions (Finance/Config/Services.php:202-203): `order.paid` → RecordOrderSettlement; `finance.refund_processed` → RecordRefundAdjustment.

## 6. Schema properties (migration audit summary — full matrix in Task 4 deliverable)

- **38 migration files** confirmed (module-owned); money columns are `INT UNSIGNED` minor units + `CHAR(3)` currency; PKs `BIGINT UNSIGNED` auto-increment; FKs default RESTRICT; **no CHECK constraints anywhere** (documented CHECK-free baseline posture).
- Payment migrations: 7 files (CreatePaymentTables, AddProviderReference, AddSettlementInvariants, AddPaymentProviderNamespacing, RefundProviderNamespacing, CreatePaymentLateRecoveries, RefundRetryRecoveryMetadata).
- Finance migrations: 4 files (CreateFinanceTables, AddFinanceIdempotencyAnchors, WidenLedgerEntryDirection, AddFinanceRefundAllocations).
- Contract manifest `scripts/database/schema-contract.json`: 38 fingerprints, 61 module tables, 596 columns, 58 unique assertions, 97 FK assertions, known_gaps `[]`, source_commit `b1d2232` (validated on the matrix runs at that tree; current HEAD has no migration changes since — matrix re-run on `649adc5` is a Task 4 item per §5.3).

## 7. Existing test inventory — behavior-execution verdict (§4.1)

All 16 spec-listed integration/feature/MySQL files + 12 unit files exist. Verified lane by lane (read of each file's setup + assertions):

| Area | Test | Lane | Executes the behavior? |
|---|---|---|---|
| Payment initiation atomicity | InitiatePaymentAtomicityTest | integration (real migrations + real repos + Spy failure injection) | YES — phase-B rollback + retry proven |
| Late recovery | PaymentLateRecoveryRepositoryTest | integration (real) | YES |
| Webhook | ProcessWebhookTest (unit) + WebhookRouteTest (feature, real HTTP + real migrations) | F + I | YES — 401 + forensics + duplicate redelivery no 2nd effect |
| Payment reconciliation | ReconcilePaymentsTest | unit (fake lane) | YES (semantics; physical uniques covered by integration lanes) |
| Refund retry/recovery | RefundRetryRecoveryIntegrationTest | integration (real) | YES |
| Refund allocation | RefundAllocationAnchorTest + RefundAdjustmentCurrencyGuardTest | integration (real) | YES |
| Finance anchors | FinanceIdempotencyAnchorsTest + FinanceRepositoryTest | integration (real) | YES — physical UNIQUE rejections |
| Payout serialization | ProcessPayoutSerializationTest | integration (outbox/audit are doubles) | YES for boundary atomicity; outbox-row side itself covered by OutboxRepositoryTest |
| Payout/refund concurrency | PayoutConcurrencyTest, RefundConcurrencyTest, RefundAllocationConcurrencyTest, RefundInitialLeaseConcurrencyTest | MySQL 8.4 CI (real child processes) | YES — real contention |
| Finance access | FinanceAccessTest | feature (real migrations; Authorizer-level for buyer denial) | PARTIAL — see F07 |
| Mock HTTP lane | PayPalHttpTransportLaneTest (real cURL vs loopback fake PayPal server) | unit lane with real transport | YES — capture/refund/resource-lookup protocol, same-key → same movement |

**No mock-asserts-on-mock pseudo-coverage found.** The failure-injection Spys are paired with integration lanes that prove the same outcomes against the real schema.

## 8. Invariant verdict matrix (FIN-INV-01..12) — REA tier

| ID | Verdict | Evidence (verified) |
|---|---|---|
| FIN-INV-01 | HOLDS | SettlePaymentSucceeded three-valued commit + attempt-row lock; verified-row guard :126-134; provider txn identity guard :141-149; late capture never false-settles |
| FIN-INV-02 | HOLDS | webhook UNIQUE (provider, provider_event_id) + re-read; finalizer terminal no-op + ONE outbox event; movement replay pre-check; MySQL R-lanes |
| FIN-INV-03 | HOLDS | provider namespaced composite uniques (ADR-0028 D5); amount never identity (ADR-0033 ladder replaces amount selection) |
| FIN-INV-04 | **DESIGN_DIVERGENCE — T-account model (F14)** | The ledger is a T-account design: the platform wallet balances per posting (residual = outstanding subsidy) and creator accounts carry credit balances = payables. The literal global per-transaction Σdebit==Σcredit does NOT hold (2-creator settlement: debits G+F vs credits 2G). Enforced laws: buyer-cash equation (payable credits − promo debits == captured T) + conservation Σcredits−Σdebits == Σpayable_credits − outstanding_subsidy — now oracle-asserted (Task 2). No runtime balance guard (F03); owner policy decision required (F14). **[2026-12-25: F03 CLOSED by FIN-CP02-F03-REM — the conservation law now guards appendTransaction as a necessary condition per batch (dropped mirror legs / spurious uncancelled legs / cross-currency rejected at the seam; mis-sized payable/subsidy stays oracle-side per the documented boundary); F14 remains the owner's design decision, which the guard ENCODES, not decides]** |
| FIN-INV-05 | HOLDS | account_key/source_key/payout_request_id UNIQUE + fail-loud duplicate-key translation |
| FIN-INV-06 | **GUARD UNREACHABLE in production** → **REMEDIATED 2026-12-25 (FIN-CP02-F01-REM)** — the projection now emits the decoded coupon_snapshot; the guard fires over the real seam (REC-11 held) | OrderSnapshotQuery omits coupon_snapshot → funding guards can never fire (F01); currently harmless only because Coupon::snapshot() hardcodes 'platform' |
| FIN-INV-07 | HOLDS | cumulative cap inside the locked reservation (ProcessRefund :215-220 + MySQL lanes) |
| FIN-INV-08 | HOLDS | same operation key re-derivation; lease + fencing (NULL-token strict); ambiguous → durable manual case, never a blind second POST |
| FIN-INV-09 | HOLDS | available = payable − active reservations under creator-account row lock (RequestPayout :130-150; ProcessPayout revalidation) |
| FIN-INV-10 | **HOLDS (remediated 2026-12-25)** | outbox append atomic everywhere; consumer idempotent; finance subscriber failures now PROPAGATE to the drain's bounded retry (F02 CLOSED — at-least-once execution with 5 attempts/2^attempts backoff, terminal 'failed' + last_error visible, manual replay via finance:replay-settlement); RecordOrderSettlement's audit row commits INSIDE the booking boundary (F05 CLOSED — rollback-together with the ledger append and account rows) |
| FIN-INV-11 | **HOLDS (remediated 2026-12-25)** | gated at cart/checkout/order/payment/refund-adjustment AND now re-asserted at the settlement/payout lanes (F04 CLOSED — settlement holds fail-closed with an audited 'finance.settlement_held_currency_invalid'; RequestPayout asserts before any side effect with canonicalization; ProcessPayout re-asserts the stored row fail-closed) |
| FIN-INV-12 | HOLDS | late recovery table + no false terminal; unresolved statuses never guessed; unresolved resource status keeps reservation open |

## 9. Findings ledger (audit findings — remediation batches are separate per §2.2)

> Severity: P1 = enforcement path dead / correctness-relevant; P2 = contract/policy gap; P3 = defense-in-depth, docs, coverage, ops.

| ID | Sev | Finding | Evidence (first-hand verified) |
|---|---|---|---|
| **F01** | P1 | `OrderSnapshotQuery::snapshotFor()` omits `coupon_snapshot` — the F-03 funding-source guards (settlement HOLD for unknown funding, refund-adjustment unsupported_funding HOLD) are unreachable in production; every couponed order takes the legacy-empty branch and settles under the ADR-0019 platform policy. FIN-INV-06 enforcement path is dead. Not currently a money error (Coupon::snapshot() hardcodes 'platform'), but the invariant CANNOT fire when a non-platform source actually appears. | OrderSnapshotQuery.php:81-96 field list (no coupon_snapshot); RecordOrderSettlement.php:119-156 reads `$snapshot->order['coupon_snapshot'] ?? null`; RecordRefundAdjustment.php:514-517; unit tests mask it by injecting snapshots containing the field (RecordOrderSettlementTest.php:138,194,205) — **CLOSED 2026-12-25 by FIN-CP02-F01-REM (plan docs/plans/2026-12-25-fin-cp02-f01-coupon-snapshot-projection-remediation.md; REC-11 flipped; projection coverage added)** |
| **F02** | P2 | Finance event-bridge subscribers catch `Throwable` and log only — the outbox row is marked processed even when settlement/refund booking failed. Delivery is at-least-once but *execution* is at-most-once with manual replay; FIN-INV-10's "atomicity per contract" holds, automatic recovery does not exist for finance commands. | modules/Finance/Config/Services.php:151-199 (both handlers) — **CLOSED 2026-12-25 by FIN-CP02-F02-REM (plan docs/plans/2026-12-25-fin-cp02-f02-subscriber-failure-semantics-remediation.md: invokable subscriber classes, no catch — the post-commit OutboxProcessor's bounded retry/backoff/terminal-'failed' machinery governs; PD-01 resolved agent-side; spark finance:replay-settlement added as the manual replay surface; CI 51807392625 GREEN after the provider-shape feedback fix)** |
| **F03** | P2 | No runtime Σdebit==Σcredit guard in `appendTransaction` — FIN-INV-04 holds by construction and tests only; any future unbalanced caller persists silently. | DatabaseLedgerTransactionRepository.php:34-104 — **CLOSED 2026-12-25 by FIN-CP02-F03-REM (plan docs/plans/2026-12-25-fin-cp02-f03-conservation-guard-remediation.md: Domain\Services\LedgerBatchConservation guards the append seam with the DOCUMENTED T-account law — necessary condition per batch, boundary recorded; the guard's first CI exposure rejected the unbalanced read-path fixture exactly as designed — plan §7; CI 51809825827 + feedback-fix 51811074003 GREEN)** |
| **F04** | P3 | Currency whitelist (IDR/USD) not re-asserted in RecordOrderSettlement / RequestPayout / ProcessPayout before account/ledger side effects — transitively held via upstream gates (PlaceOrder :211 etc.); refund lane does gate (P2-RR-08). | RecordOrderSettlement.php:100-106; RequestPayout.php:76-107 — **CLOSED 2026-12-25 by FIN-CP02-F04+F05-REM (plan docs/plans/2026-12-25-fin-cp02-f04-f05-settlement-lane-hardening-remediation.md: the whitelist re-asserted at all three lanes — settlement holds fail-closed audited, payout-request asserts before side effects with canonicalization, payout-processing re-asserts the stored row; CI 51808894038 GREEN)** |
| **F05** | P3 | `RecordOrderSettlement` writes its audit row AFTER the ledger commit — an audit-write failure leaves a settled ledger without its audit trail (asymmetric vs refund/payout lanes which are fully in-boundary). | RecordOrderSettlement.php:212-225 vs appendTransaction's own transStart — **CLOSED 2026-12-25 by FIN-CP02-F04+F05-REM (the booking — accounts, entries, append, audit row — commits inside ONE AtomicTransaction boundary; an audit-write failure rolls the whole settlement back incl. the lazily-created account rows; CI 51808894038 GREEN)** |
| **F06** | P3 | `spark payment:resolve-refund` (and retry/reconcile CLI) carry no in-code permission gate — the operator id is a self-asserted `--by` parameter (evidence IS mandatory; authorization is procedural). Spec security check "manual recovery requires actor and evidence": evidence enforced, actor authenticity is CLI-procedural. | ResolveRefundCommand.php:58-66; ResolveRefundManually.php:85-102 — **CLOSED 2026-12-25 by FIN-CP02-F06+F07-REM (plan docs/plans/2026-12-25-fin-cp02-f06-f07-authorization-evidence-remediation.md: the operator gate is ENFORCED in the use case — ActorContextFactory::forUserId resolves the self-asserted id against the real RBAC directory and requires finance.refunds.process; unknown/unprivileged operators get an audited refusal + typed exception; audit §6 check 3 now HOLDS; CI 51811074003 GREEN)** |
| **F07** | P3 | Authenticated-but-unauthorized denial of `/admin/finance*` is asserted at the Authorizer level, not via an authenticated HTTP request (guest redirect is HTTP-proven; buyer denial is not route-proven). | FinanceAccessTest.php:130-142 — **CLOSED 2026-12-25 by FIN-CP02-F06+F07-REM (authenticated buyer AND creator HTTP requests to /admin/finance now assert the 403 denied state with no data leak — the Authorizer-level caveat closed; CI 51811074003 GREEN)** |
| **F08** | P3 | ADR-0029 wording drift: "webhook lane resolves movement replays … before the bound check" — the webhook refund lane contains no bound check at all (the finalizer's exact-identity agreement replaced it; the cap lives in ProcessRefund). Invariant holds; documentation does not match the code. | ProcessWebhook.php:697-803; refundedTotalMinorFor sole caller = ProcessRefund.php:215 — **CLOSED 2026-12-26 by FIN-CP02-F08-F10-REM (ADR-0029 Decisions 3 & 4 amended with dated correction notes — the cumulative bound lives in `ProcessRefund` alone, the webhook lane contains no bound check, the finalizer's exact-identity agreement is the lane's guard; docs now match the code; CI 51813770857 GREEN)** |
| **F09** | P3 | `SettlePaymentSucceeded` is the one money-critical command NOT on `AtomicTransaction::run` (hand-rolled equivalent protocol; self-acknowledged in AtomicTransaction.php:82-86). Acceptable documented exception; recorded for completeness. | SettlePaymentSucceeded.php:107-338 |
| **F10** | P3 | `ReconcileRefundsCommand` exits 0 when only manual-review backlog exists — exit-code-based scheduling treats manual-review cases as success. | ReconcileRefundsCommand.php:94 — **CLOSED 2026-12-26 by FIN-CP02-F08-F10-REM (the ops decision resolved agent-side: a manual-review backlog is operator attention, not success — `ReconcileRefundsExitCode` resolves 0 CLEAN / 1 SCAN_FAILURE (the pre-existing semantics, precedence) / 2 MANUAL_REVIEW_BACKLOG; the command keys summary color + exit on the durable `listOpen` worklist; CI 51813770857 GREEN)** |
| **F11** | P3 | Schema report drift (spec §5.3): docs/audit/SCHEMA-CONTRACT-MATRIX/VALIDATION-REPORT.md still records the `a9d1743c` era (29 migrations / 57 module tables / 539 columns / 49 unique / 86 FK) vs current contract (38 / 61 / 596 / 58 / 97 @ source_commit b1d2232). Also MigrationsGateCommand comment drift ("71 tables"/"70 FK" vs coded 72/72). → Task 4 regenerates. | VALIDATION-REPORT.md:4,10,18-28; app/Commands/MigrationsGateCommand.php:51,62 |
| **F12** | Obs | Lock-order asymmetry: F-04 ordering (txn→webhook→refund) is a refund-lane property; `payment_failed` locks webhook→attempt; `payment_succeeded` pre-locks only the attempt row. No cross-lane deadlock hazard identified (webhook rows are per-event-id). | ProcessWebhook.php:430/:439 vs :704/:716 |
| **F13** | Obs | `ProcessRefund` has no production HTTP/CLI surface yet (the `finance.refunds.process` permission is reserved for the future Admin surface; the class is reachable only through module Services wiring). Refund initiation is currently an internal/audit-surface operation — recorded as scope posture, not a defect. | ProcessRefund.php:69-73; Permissions.php:44 |
| **F14** | P2/policy | The ledger is a T-account design, NOT globally-balanced double-entry: a plain 900 settlement posts credits 1800 vs debits 900 (the open 900 is exactly the payable claim); no cash/bank account exists for subsidies or payouts. FIN-INV-04's literal per-transaction global balance reading does not hold BY DESIGN — the real conservation laws are the buyer-cash equation and Σcredits−Σdebits == Σpayable_credits − outstanding_subsidy (now oracle-asserted). **POLICY_DECISION_REQUIRED:** accept the T-account model as documented or migrate to a globally-balanced chart of accounts. Discovered by the Task-2 independent oracle; living evidence: `FinancialReconciliationInvariantTest::testLedgerDesignIsTAccountNotGloballyBalancedDoubleEntry`. | RecordOrderSettlement.php:166-197 (leg construction) |

**Policy decisions required (not defects, per §2.4 guard):**
- PD-01: Retry policy for failed finance event-subscriber execution (F02) — auto-retry with redelivery vs. the current deliberate at-most-once-execution + manual replay posture. Owner decision.
- PD-02: Fee>0 / tax>0 couponed-refund formula (DEC-010 fail-closed HOLD posture is the accepted interim).
- PD-03: Whether commission rules should ever feed ledger arithmetic (currently dormant: snapshot only, item fee_minor drives legs).

**Scope discrepancy (spec §1.2 — unchanged, owner-side):**
- Affiliate/referral: PRD v2.2 lines 242/549 place them in Post-MVP → `POST_MVP_SCOPE` (confirmed against PRD).
- Escrow/service marketplace: no PRD/module definition found → `SCOPE_UNCONFIRMED`.
- Milestone/split settlement: no PRD/module definition found → `SCOPE_UNCONFIRMED`.
None of these are treated as audited or as production gaps; they are scope decisions pending owner resolution.

## 10. ADR reconciliation (0028/0029/0032/0033/0034 verified)

| ADR | Claim verified | Verdict |
|---|---|---|
| ADR-0028 | account_key / source_key / payout UNIQUE; provider namespacing composite uniques; repository provider-aware lookups | CONFIRMED in schema + writers |
| ADR-0029 | AtomicTransaction 3-state on money commands; session-own idempotency key; cumulative refund reservation; webhook lane locks | CONFIRMED except: SettlePaymentSucceeded documented exception (F09); ~~webhook-lane bound-check wording drift (F08)~~ — corrected 2026-12-26 (FIN-CP02/F08: ADR Decisions 3 & 4 amended; the docs match the code) |
| ADR-0032 | cumulative delta booking; anchor tables + lockForOrder identity locking; deterministic allocation (ascending creator_id, final remainder); held taxonomy | CONFIRMED |
| ADR-0033 | five-identifier model; pure key derivation; exact correlation ladder; webhook never creates refund rows | CONFIRMED |
| ADR-0034 | 45−5=40-day window; lease/fencing; canonical finalizer; refund_recovery_cases durability; recovery-case verdict agreement (ADR-0035 amendment) | CONFIRMED |

## 11. Execution status after Task 1

- [x] main SHA confirmed before audit start (`649adc5`, clean, in sync with origin)
- [x] ADR-0028..0037 read and reconciled against source (0036/0037 via remediation records + commit log)
- [x] checkout/settlement/refund/payout/outbox traced to repository methods, predicates, locks, unique anchors, transaction boundaries
- [x] PRD/tree reconciliation + scope-discrepancy table (§9)
- [x] REA map with exact paths/symbols (this document)
- [x] Task 2 — REC-01..REC-12 independent reconciliation oracle (`tests/integration/Modules/Finance/FinancialReconciliationInvariantTest.php`; CI run `51783673271` @ `e070b7f` SUCCESS) — plus the F14 T-account design divergence discovery
- [x] Task 4 schema report regen — `docs/audit/SCHEMA-CONTRACT-MATRIX/VALIDATION-REPORT.md` v2.0 from the current manifest (38/72/61/596) + matrix re-run on current HEAD (run `51784007481`, all 3 jobs SUCCESS @ `e070b7f`)
- [x] Task 5 scale/measurement lane (`tests/mysql-concurrency/FinancialScaleMeasurementTest.php`; final CI `51785586016` @ `329dcfe` SUCCESS — measurements recorded in the FIN-CP02 report §8)
- [x] Final report — `docs/audit/FIN-CP02/FIN-CP02-REPORT.md` (CREDENTIALLESS_READY agent-side + PRODUCTION_GAPS_DEFERRED owner-side; F01-F14 dispositions; PD-01..04)
