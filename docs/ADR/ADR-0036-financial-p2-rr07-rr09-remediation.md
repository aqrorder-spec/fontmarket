# ADR-0036 — Financial P2 remediation: RR-07 / RR-08 / RR-09 (+ P2-FIN-RR-11 amendment)

**Status:** ACCEPTED (2026-12-25, financial P2 follow-up instruction — issues #2/#3/#4; evidence recorded in the P2 remediation plan `docs/plans/2026-12-25-financial-p2-rr07-rr09-remediation.md` and the closeout ledger). AMENDED 2026-12-25 by the P2-FIN-RR-11 follow-up — new D4 (`docs/plans/2026-12-25-financial-p2-rr11-paypal-uplink-origin-validation.md`, PR #8).
**Scope:** Payment refund initial-attempt ownership (RR-07), Finance currency fail-closed guard (RR-08), PayPal recovery capture-identity proof (RR-09), PayPal `up`-link strict configured-origin validation (RR-11 amendment D4).
**Relation:** Extends ADR-0034 (retry & recovery) and ADR-0035 (financial P1 remediation) without rewriting either; the closed P1 controls (F-04 lock order, refund-cap serialization, operation identity, provider idempotency key derivation, strict retry lease fencing incl. stored NULL, recovery-case CAS/verdict agreement, webhook convergence, cumulative refund allocation) are preserved unchanged.

## Context

The financial re-audit left three P2 findings OPEN (#2/#3/#4):

1. **RR-07** — the initial `ProcessRefund` provider call started without the local retry lease; a retry worker could issue a second provider call for the same operation during that window. The deterministic PayPal-Request-Id and provider idempotency were real but undocumented-per-adapter controls at the local ownership layer.
2. **RR-08** — `RecordRefundAdjustment`'s first currency guard short-circuited on an EMPTY snapshot currency (`$orderCurrency !== '' && …`), so a missing/null/whitespace currency could flow into `lockOrCreateAnchor()` with the raw event currency; downstream used repeated ad-hoc `strtoupper(trim())` canonicalization.
3. **RR-09** — `RefundGatewayResource::captureId` was nullable; the generic finalizer compared capture identity only when non-null; a PayPal recovery resource with a missing/malformed/foreign `up` link could pass verification without ever proving which capture it refunds.

## Decisions

### D1 (RR-07) — ONE local ownership contract for the initial attempt and every retry

The reservation boundary itself commits the initial lease identity atomically with the refund row: inside the existing `AtomicTransaction` (payment-transaction anchor locked first → cap re-validation → insert + audit), `ProcessRefund` persists `updateRetryMetadata(id, firstProviderRequestAt (write-once, unchanged), attempts=1, lastAttemptAt=now, 'LEASE-'.OpaqueId, now + RetryRefundOperation::LEASE_TTL_MINUTES)`. No phase exists where the reservation is visible but unowned; a retry worker meeting the live initial lease answers typed already-in-progress with zero provider I/O.

- The TTL is the SAME constant the retry lane claims under (15 min) — one ownership contract, no second lease implementation. The PayPal transport timeout (connect 5 s / read 20 s) is far inside the TTL; ownership is never renewed — an expired initial lease is reclaimable with a fresh token and the late worker is fenced by the finalizer's strict token equality.
- The initial attempt's lease token rides the SAME canonical `FinalizeRefund` (finalize/anchorUnresolved) the retry workers use; the existing strict fence (stored-NULL included, P1-FIN-RR-05) now protects the initial lane. A fenced late worker answers the canonical committed state (terminal → the finalizer's own idempotent no-op precedes the fence; open → the honest open view) with zero mutation of the newer owner's lease/status/movement/order/audit/outbox.
- An ambiguous transport failure releases ONLY the attempt's own token through the `releaseLeaseIfOwned()` CAS (mirroring the retry lane); the reservation and the write-once anchor are untouched.
- A converging webhook remains independent of the lease (no token, fence skipped, terminal commit releases the lease) — proven against the initial lane by the M-R2 race.
- Adapter capability evidence (checked 2026-12-25, recorded in the P2 plan §0): PayPal-Request-Id documented ("stores … for a period of time", same-key replay safe, refund example retention "up to 45 days", https://developer.paypal.com/api/rest/requests/); the fake adapter's journal dedup proves local orchestration only. The conservative posture stands: no automatic POST replay for providers without a documented retention window (null policy), never at the boundary (PayPal 45 − 5 = 40 days from the write-once first-request anchor).

### D2 (RR-08) — canonical currency validation before any allocation-anchor or ledger work

`RecordRefundAdjustment` canonicalizes both currencies exactly once (`strtoupper(trim())`) immediately after the snapshot read and BEFORE the idempotency check, the anchor path, and every ledger write, validating both against the canonical marketplace policy `Common\Money\SupportedCurrencies` (IDR + USD, ADR-0024/ADR-0024's owner decision) — reused, never a second allowlist, never PayPal's provider list.

- Fail-closed taxonomy with stable auditable reasons: missing/empty/whitespace → `currency_missing`; malformed/unsupported → `currency_invalid`; canonical disagreement → `currency_mismatch`. An EMPTY event currency is no longer a silent payload skip — with an order id + refund reference available it is the auditable held outcome; only payloads without actionable anchors skip silently.
- The canonical value is the only value flowing downstream (anchor, replay guard — kept as defense-in-depth, accounts, entries, transaction, audit contexts); all ad-hoc canonicalization repeats were removed.
- Held outcomes produce no anchor, no cumulative/subsidy/creator advance, no ledger transaction/entries, no ledger-account side effects — proven on the real Finance schema (integration lane) and by redelivery/replay (invalid events never mutate state; a valid event still books exactly once after held outcomes).
- The invalid path holds BEFORE anchor creation, so it cannot race an anchor by construction; the valid-event serialization evidence is the existing MySQL allocation-concurrency lane.

### D3 (RR-09) — PayPal recovery must prove the original capture; the policy is provider-specific

Provider-contract decision (checked 2026-12-25): PayPal's refund resource documents the original-capture relationship ONLY through the `up` link (`rel=up`, `href=https://api-m.paypal.com/v2/payments/captures/{id}` — official Show-refund-details sample, https://developer.paypal.com/api/payments/v2/refunds-get); the refund object's documented field list carries no alternate authoritative original-capture identity (https://developer.paypal.com/sdk/payment/v2/definitions/refund); the docs do not guarantee the link is always present. Local contract: the PayPal recovery lane REQUIRES the capture proof.

- New `RefundCaptureIdentityPolicy` (Payment-module provider capability seam, mirroring `RefundRetryPolicy`): paypal → required; every other provider → not required — a PayPal-specific requirement is never imposed blindly on adapters whose provider expresses capture identity differently. A future provider adds itself with the same documented evidence.
- The PayPal adapter parses the `up` link through the strict documented shape: the path must be exactly `/v2/payments/captures/{id}` on a PayPal API host (`*.paypal.com`); a foreign host, a refunds path, a trailing-token trap, or relative junk yields `captureId = null` (never a guessed trailing segment; the href is never fetched). **D4 amendment (P2-FIN-RR-11): the `*.paypal.com` host acceptance is superseded — the comparison is exact CONFIGURED-origin equality (see D4).**
- `RetryRefundOperation::recoverKnownMovement()`, after the existing movement-id/custom-id/status identity checks and BEFORE finalization: provider requires capture + resource capture missing → release lease (CAS) + durable manual-review case `RefundRecoveryCase::REASON_CAPTURE_IDENTITY_MISSING` (`capture_identity_missing`). No terminal refund status, no order mutation, no `finance.refund_processed` outbox event, no Finance ledger booking from an unproven recovery. A FOREIGN capture id (non-null, ≠ the locked transaction's `provider_txn_id`) still refuses through the finalizer's `capture-mismatch` → typed mismatch → manual review (existing P1-FIN-RR-04 lane).
- Scope: the RECOVERY lane (the audited finding). The webhook lane keeps its own exact-correlation ladder (movement id + custom_id + capture-as-correlation-hint) unchanged.

### D4 (P2-FIN-RR-11) — the up link trusts ONLY the configured origin

Follow-up hardening of D3's parser (2026-12-25, instruction `upload/financial-follow-up-rr11-paypal-uplink-origin-validation.md`; implementation on branch `fix/payment-p2-fin-rr-11-paypal-uplink-origin`, PR #8): the `up` link's `href` is untrusted provider response data and may yield a capture id ONLY when it is a syntactically valid ABSOLUTE HTTPS URL whose normalized origin equals the CONFIGURED `payment.paypal.apiBaseUrl` (sandbox `api-m.sandbox.paypal.com` or live `api-m.paypal.com` — the deployment-selected value, never a response-supplied host) and whose path is exactly `/v2/payments/captures/{id}` with exactly one opaque `[A-Za-z0-9_-]+` segment (never urldecoded).

- Supersedes the D3 `*.paypal.com` suffix acceptance: the comparison is exact origin equality — lowercased scheme/host, default-port semantics (omitted == 443; an explicitly configured port compares consistently) — never a suffix or wildcard match, never a raw-substring compare. Sandbox and live origins never cross (a live-origin link is FOREIGN to a sandbox-configured adapter and answers null).
- Fail-closed taxonomy at the adapter boundary: relative, protocol-relative, path-relative, non-HTTPS (http/ftp/…), foreign-origin, user-info (`user:pass@` both directions), non-default port, query string, fragment, malformed path (refunds path, nested/trailing/empty segments), percent-encoded separators/traversal, surrounding or embedded whitespace, control characters, and backslashes all yield `captureId = null`. The href is DATA to parse — never fetched, never redirected, never DNS-resolved; no trailing-token or final-segment fallback exists.
- Multiple `up` links policy (deterministic): INVALID links are ignored; a later valid link is accepted; IDENTICAL valid links converge on the same id; CONFLICTING valid ids are ambiguous and fail closed (null).
- An invalid CONFIGURED origin (non-HTTPS, missing host, user-info, query/fragment, a path, or an invalid port) fails the adapter CLOSED with a typed `GatewayUnavailable` configuration error rather than accepting arbitrary response links; an ordinary untrusted link shape itself never throws — it returns null (the existing provider resource parsing behavior is otherwise preserved).
- Recovery behavior is UNCHANGED from D3: null capture + provider requirement → lease CAS-release + durable `capture_identity_missing` manual review BEFORE finalization, zero financial side effects; a valid exact capture still passes through the canonical finalizer's exact comparison (a FOREIGN capture id at the trusted origin remains a capture mismatch → `resource_contradictory`). A future additional PayPal API origin must be an explicit configuration/allowlist decision with tests, never a hostname pattern.

## Consequences

- The initial and retry attempts share one lease/ownership protocol; the RR-07 race set (initial vs retry M-R1, initial vs webhook M-R2, expired/reclaimed + fenced late initial worker M-R3, ambiguous response + same-key recovery M-R4) is MySQL 8.4 independent-process evidence, alongside the preserved R1–R13 regressions.
- Invalid/missing currencies can never create or mutate an allocation anchor or ledger entry and always leave an auditable held outcome.
- A PayPal recovery cannot finalize without the provider-proven original capture; unproven recoveries route to durable manual review with zero financial side effects.
- An untrusted `up` link can produce a capture id ONLY from the exact configured HTTPS origin and the exact documented captures path — no environment crossover, no suffix match, no fetch, no fallback parsing (D4).
- Provider claims remain evidence-bound: the fake adapter's semantics are local-only; same-key-different-payload behavior is undocumented for PayPal and never relied upon.

## Evidence pointers

Implementation + regression test names + CI runs: `docs/plans/2026-12-25-financial-p2-rr07-rr09-remediation.md` and the issue closeout comments (#2/#3/#4); the final green CI run on the remediation source SHA is the release evidence. D4/RR-11: `docs/plans/2026-12-25-financial-p2-rr11-paypal-uplink-origin-validation.md` (implementation record) + PR #8 CI runs on the implementation SHA.
