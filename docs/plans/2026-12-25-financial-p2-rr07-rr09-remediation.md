# Plan — Financial P2 Remediation: RR-07 / RR-08 / RR-09 (Batches M → N → O)

**Date:** 2026-12-25 (Asia/Jakarta)
**Directive:** `upload/financial-follow-up-rr07-rr09.md` (uploaded instruction; P2 financial hardening)
**Baseline:** `104dda1957e12c1872693343c19b53a5ee725649` — verified identical to `origin/main` at start (2026-12-24 15:28:34 +0000). CI evidence verified on the baseline: Main CI run 51614916217 SUCCESS on `104dda19`; source run 51613050008 SUCCESS on `df3b12e3`; schema matrix run 51609813618 SUCCESS. Issues #2/#3/#4 confirmed OPEN (`audit-follow-up`).
**Order:** Batch M (RR-07) → Batch N (RR-08) → Batch O (RR-09), each independently reviewable/revertable. No unrelated refactoring rides along.

---

## 0. Provider-contract evidence (authoritative, checked 2026-12-25)

| Claim | Source | Exact evidence |
|---|---|---|
| PayPal-Request-Id is an idempotency key | https://developer.paypal.com/api/rest/requests/ | "PayPal-Request-Id contains a unique user-generated ID that the server stores for a period of time." "Use this header to enforce idempotency on REST API POST calls." |
| Same-key replay does not duplicate the operation | same page | "You can make these calls any number of times without concern that the server creates or completes an action on a resource more than once." |
| Retention for the refund example | same page | "The user can make the call again with the same ID in the PayPal-Request-Id header for up to 45 days." |
| Key reuse with a *different* payload | not documented | "undocumented" — never relied upon; the conservative policy stands (replay only within 45 − 5 = 40 days, from the persisted write-once `first_provider_request_at`). |
| Refund resource lookup exists | https://developer.paypal.com/api/payments/v2/refunds-get (GET /v2/payments/refunds/{refund_id}) | documented endpoint + 200 sample body |
| Refund resource's `up` link → the original capture | same page, 200 sample | `"links": [ {"rel": "self", "method": "GET", "href": "https://api-m.paypal.com/v2/payments/refunds/1JU08902781691411"}, {"rel": "up", "method": "GET", "href": "https://api-m.paypal.com/v2/payments/captures/2GG279541U471931P"} ]` |
| `links` description | refund object definition (https://developer.paypal.com/sdk/payment/v2/definitions/refund) | "An array of related HATEOAS links." |
| `up` always present? | same definitions page | **Not documented as mandatory.** No always-present guarantee exists. |
| Alternate authoritative original-capture field? | refund object field list | Field list (status, status_details, id, amount, invoice_id, custom_id, acquirer_reference_number, note_to_payer, seller_payable_breakdown, total_refunded_amount, payer, links, create_time, update_time) carries **no alternate original-capture identity**. The `up` link is the only documented relationship. |

**Registered adapters** (discovered from `modules/Payment/Infrastructure/DatabaseProvider.php` match on `PaymentRules::provider()`; `payment.provider = fake` default per `env.example`):

| Capability | `fake` (FakePaymentGateway — default) | `paypal` (PayPalPaymentGateway) |
|---|---|---|
| Idempotency-key support | In-process journal dedup by `providerRequestId` (local orchestration ONLY — proves nothing about any real provider) | `PayPal-Request-Id` header on POST /v2/payments/captures/{id}/refund (documented) |
| Key scope | process-local | PayPal REST POST calls (provider-defined account/endpoint scope, documented as request-level) |
| Retention | undocumented (null policy) | documented "up to 45 days" for the refund example → local policy 40 days (45 − 5 margin) |
| Same-key/same-payload replay | deterministic same movement (journal) | "any number of times … not more than once" (documented) |
| Same-key different-payload | undocumented | undocumented — never relied upon |
| Correlation | journal custom id | `custom_id` returned on the refund resource + webhook resource |
| Lookup/recovery | journal movement lookup | GET /v2/payments/refunds/{refund_id} (movement id is the authoritative identity; 404 → null = unknown movement, not proof of absence) |
| Ambiguous transport | fail-closed posture | timeout/conn-loss → reservation stays open; within the documented window replay the same key; outside it / undocumented → manual review |

Test doubles (`ScriptedStatusGateway`, `ChildScriptedGateway`) validate local orchestration only — they are NOT providers and prove no provider semantics (per the P1 policy comment in `RefundRetryPolicy`).

---

## 1. Batch M — RR-07: one local ownership contract for the initial attempt and retries

### Root cause (verified in source)
`ProcessRefund` commits the reservation (+ `finance.refund_requested` audit, write-once `first_provider_request_at`) and then calls the provider OUTSIDE the transaction **without claiming the retry lease**. `settle()` calls `FinalizeRefundOperation::finalize()/anchorUnresolved()` with `leaseToken: null`, skipping the fencing check. During that HTTP window a retry worker can claim the same operation and issue a second provider call.

### Design (code changes)

**`modules/Payment/Application/Commands/ProcessRefund.php`** (only file whose behavior changes; the claim mechanism itself is reused, not duplicated):

1. Inside the EXISTING reservation `AtomicTransaction` (lock payment-transaction anchor first → re-validate → cap check → insert + audit), additionally persist the **initial lease identity** atomically with the reservation: `updateRetryMetadata($insertedId, firstProviderRequestAt (write-once, unchanged value), attempts=1, lastAttemptAt=now, 'LEASE-'.OpaqueId, now + RetryRefundOperation::LEASE_TTL_MINUTES)`. There is no phase where the reservation is visible but unowned.
2. Provider HTTP stays outside the transaction (unchanged). Same deterministic `RefundGatewayRequest::deriveProviderRequestId($refundRef)` key (unchanged).
3. `settle()` now carries the initial attempt's lease token into the SAME canonical `FinalizeRefund` (both `finalize()` and `anchorUnresolved()`): the finalizer's strict-equality fence (incl. NULL semantics, P1-FIN-RR-05) now protects the initial lane too.
4. Ambiguous transport failure: release ONLY through the token-guarded `releaseLeaseIfOwned()` CAS (same private release wrapper semantics as the retry lane), reservation + `first_provider_request_at` preserved, `GatewayUnavailable` still surfaces.
5. A late initial worker fenced by a newer claim (`RetryClaimStale` from the finalizer): re-read the canonical row and answer its committed state honestly (terminal → committed view via the finalizer's own idempotent no-op path — that path precedes the fence; open → the open row's view). Zero mutation of the newer owner's lease/status/movement/order/audit/outbox.
6. Webhook independence (§2.3 #11): webhooks still pass no token, skip the fence, converge; the initial worker then observes the committed terminal state as a no-op (proven by M-R2).

**Lease lifecycle answers (§2.4, recorded in the ProcessRefund docblock + ADR-0036):**
- Initial lease TTL = the SAME `RetryRefundOperation::LEASE_TTL_MINUTES` (15 min) — one contract, one constant, no second lease implementation.
- Max provider HTTP timeout: PayPal transport is connect 5 s / read 20 s (`CurlPayPalHttpTransport`), ≈ 1.3% of the 900 s TTL. A provider request cannot legitimately outlive the lease; ownership is not renewed — an expired lease is reclaimable with a FRESH token and the stale worker is fenced by token equality.
- PHP dies after reservation/claim commit before the provider call: the lease persists and expires by TTL; a retry re-claims after expiry; the write-once anchor never extends (a crash before the call expires the retention window EARLY — safe).
- Provider completed but client timed out: ambiguous posture — reservation open, lease CAS-released; within the documented window the retry replays the SAME key (PayPal dedups; fake/manual review otherwise — `RefundRetryPolicy`).
- Webhook finalizes while the initial request is in flight: idempotent no-op for the late worker (M-R2).
- A stale initial worker cannot finalize after a reclaim: token fence (M-R3).

### Tests (TDD; each red before the change where feasible given CI-only execution)

**Unit (`tests/unit/Modules/Payment/ProcessRefundTest.php`):**
- initial attempt atomically carries the lease (token non-null pre-settle; after settle the finalizer released it; attempts=1; write-once anchor preserved);
- the initial provider request id is `refund-` + refundRef (journal);
- transport failure: lease CAS-released, reservation open, write-once anchor unchanged;
- unresolved answer: movement anchored, lease released, reservation open;
- fenced late initial worker (newer token injected mid-provider-call by a gateway double): no mutation, honest open view, no audit/outbox effects.

**MySQL 8.4 (new `tests/mysql-concurrency/RefundInitialLeaseConcurrencyTest.php`, independent processes, zero skips):**
- **M-R1** initial vs retry: A holds mid-provider-call after reservation+lease commit; B retries → typed already-in-progress, NO provider call (null journal), attempts not advanced; one row/one movement after A completes.
- **M-R2** initial vs webhook: webhook converges while A holds; A's settle is the committed no-op; exactly one outbox event / one order mutation / one terminal audit.
- **M-R3** expired initial lease: parent expires A's lease; B reclaims (holding); A returns late → fenced, zero mutation of B's lease/state; B converges once.
- **M-R4** ambiguous response + same-key recovery: A's response lost (transport failure, lease released, anchor frozen); B replays the SAME key within the window → same deterministic movement, one row, one event.

Existing R11/R13 lease-fencing, R5–R10, webhook/recovery and retention-window tests must stay green unchanged.

---

## 2. Batch N — RR-08: canonical currency validation before any allocation/ledger work

### Root cause (verified in source)
`RecordRefundAdjustment` guard `if ($orderCurrency !== '' && event !== snapshot) hold` — an absent/empty/whitespace snapshot currency bypasses the first guard and flows into `lockOrCreateAnchor()` with the RAW (uncanonicalized) event currency; downstream uses repeated ad-hoc `strtoupper(trim())` (anchor, replay guard, accounts, entries, transaction).

### Design (code changes)

**`modules/Finance/Application/Commands/RecordRefundAdjustment.php`:**
1. `handle()` payload guard keeps refundRef/orderId/amount shape checks (malformed payload with no actionable anchors → documented silent skip); an EMPTY currency is no longer a silent skip — it flows into the boundary for the auditable held outcome.
2. Inside `adjust()`, immediately after the snapshot read and BEFORE the idempotency check + anchor work:
   - canonicalize ONCE: `$eventCurrency = strtoupper(trim($currency))`, `$snapshotCurrency = strtoupper(trim((string)($snapshot->order['currency'] ?? '')))`;
   - missing (either empty) → `hold('currency_missing', …)`; malformed/unsupported (either not in the canonical policy) → `hold('currency_invalid', …)`; differing canonical values → `hold('currency_mismatch', …)`;
   - the canonical policy is **`Common\Money\SupportedCurrencies`** (`['IDR','USD']`, owner decision 2026-12-22) — reused, NOT duplicated; PayPal's provider list is explicitly NOT the Finance policy.
3. Only canonical `$eventCurrency` flows downstream: `lockOrCreateAnchor()`, the anchor replay guard (kept as defense-in-depth), accounts, entries, transaction, audit contexts. All ad-hoc `strtoupper(trim())` repeats removed.
4. Held outcomes: auditable (`finance.refund_adjustment_held_currency_*`), no anchor, no cumulative/subsidy/creator advance, no ledger transaction/entries, no account side effects.

### Tests
**Unit (`RecordRefundAdjustmentTest` additions):** missing key / explicit null / '' / whitespace snapshot currency; empty+whitespace event currency; malformed + unsupported (both sides); `usd`→`USD` canonicalization proceeds and books; mismatch held; pre-existing anchor different currency held on replay. Every invalid case asserts: no ledger transaction, no entries, no anchor, no cumulative advance, no per-creator applied change, expected held audit action+context.
**Integration (new `RefundAdjustmentCurrencyGuardTest`, REAL Finance schema/repos):** no persistence-layer side effects on the real schema (no `finance_refund_allocations`, `ledger_transactions`, `ledger_entries`, `ledger_accounts` rows); replay after a held result mutates nothing; a valid event still books the correct single allocation; legacy/corrupt snapshot (currency nulled via SQL) held.
**Concurrency:** the invalid-currency path holds BEFORE any anchor work — it cannot create or race an anchor by construction (recorded here as the design answer to §3.4 "if the code path can race anchor creation": it cannot). Real-schema MySQL evidence for the valid-event serialization already exists in `RefundAllocationConcurrencyTest` and stays green.

---

## 3. Batch O — RR-09: PayPal refund recovery must prove the original capture

### Provider-contract decision (§4.2 — decided BEFORE implementation, evidence table above)
PayPal documents the refund resource's original-capture relationship ONLY through the `up` link (sample: `rel=up` → `…/v2/payments/captures/{id}`); the field list carries no alternate authoritative original-capture identity; docs do NOT guarantee the link is always present. Therefore the PayPal recovery lane treats the original-capture identity as REQUIRED evidence: a resource that cannot prove it (missing/blank/malformed/foreign `up` link) routes to durable manual review BEFORE finalization. This is a PayPal-specific policy (constraint #9): no other provider is imposed this requirement.

### Design (code changes)
1. **`PayPalPaymentGateway::captureIdFromUpLinkHref()`** — strict documented-shape parsing: host (when present) must be a PayPal API host (`*.paypal.com`), path must match `^/v2/payments/captures/{id}$`; anything else (foreign host, refunds path, trailing-token trap, relative junk) yields `''` → `captureId = null`. The href is never fetched; no arbitrary-URL trust.
2. **New `modules/Payment/Domain/Services/RefundCaptureIdentityPolicy`** (mirrors `RefundRetryPolicy`'s provider-capability shape): `paypal → true`, every other provider `false`, with the doc citations; the policy seam stays inside the Payment module (provider-specific rules never leak to Finance/Order).
3. **`RetryRefundOperation::recoverKnownMovement()`** — after the existing movement-id/custom-id/status identity checks and BEFORE the finalizer: if the provider's recovery contract requires capture identity and the resource's `captureId` is null/blank → release lease (CAS) + durable manual-review case with NEW reason `RefundRecoveryCase::REASON_CAPTURE_IDENTITY_MISSING` (`capture_identity_missing`). No order mutation, no `finance.refund_processed` outbox event, no terminal refund status, no Finance ledger booking. A FOREIGN capture id (non-null ≠ locked transaction's `provider_txn_id`) already refuses through the finalizer's `capture-mismatch` → typed mismatch → manual review (existing P1-FIN-RR-04 lane, proven by tests).
4. Webhook lane scope decision (recorded): RR-09's issue names the RECOVERY path; the webhook lane keeps its own exact-correlation ladder (movement id + custom_id + capture-as-correlation-hint) and is out of this batch's scope.

### Tests
**Adapter (`PayPalGatewayTest`):** well-formed `up` → exact capture id; missing `up` → null; empty/blank href → null; malformed path (refunds path, trailing 'up') → null (never a trailing token); foreign host (valid captures path on evil.com) → null; URL-encoded id decoded; relative path → null.
**Retry-lane unit (`RetryRefundOperationTest` additions with `ScriptedStatusGateway` extended for scripted `refundResource` + `providerId: 'paypal'`):** exact refund id + custom id + amount/currency + MISSING capture → manual review (`capture_identity_missing`), no finalization, case row durable, lease released; full identity INCLUDING capture → recovery completes through the canonical finalizer; foreign capture → manual review, no terminal; malformed link (adapter-level) treated as missing.
**Integration (`RefundRetryRecoveryIntegrationTest` additions, real schema):** missing capture → open case + audit, refund stays open, no outbox/order/ledger effects, atomicity of the case+audit; exact capture → converges; foreign capture → refused; unknown status stays unresolved (existing); RR-04 exact refund-id/custom-id tests stay green.

---

## 4. Verification gates (per batch, then combined)

Focused unit → module integration → full suite → security harness → MySQL 8.4 concurrency suite (zero skips; M-R1..M-R4 + R1–R13) → migration gate → composer audit → frontend/Vite build → Schema Contract Matrix (required: repository contract/`tests` changes may touch schema-consumers; trigger it explicitly). Local execution is impossible in this sandbox (no PHP/composer/MySQL) — all evidence is the GitHub Actions runs tied to the source SHA; feedback rounds recorded in the closeout report.

## 5. Documentation & issue closeout (after CI green, never before)

1. New `docs/ADR/ADR-0036-financial-p2-rr07-rr09-remediation.md` (amendment-style decisions: M/N/O above, provider citations, capability matrix).
2. This plan file + one `docs/PROGRESS.md` row distinguishing RR-07/RR-08/RR-09 evidence.
3. `docs/audit/` financial register/traceability update if it is the canonical audit state source.
4. GitHub issues #2/#3/#4 updated with source commits, test names, CI run URLs; CLOSED only with green evidence on the final SHA.
5. Final report: evidence table (finding / commit / focused tests / integration-concurrency proof / CI run / issue state) + unproven items explicitly listed (fake adapter provider semantics remain local-only; same-key different-payload behavior undocumented).
