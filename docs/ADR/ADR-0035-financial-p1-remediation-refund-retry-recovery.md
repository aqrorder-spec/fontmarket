# ADR-0035 — Financial P1 remediation: refund retry & recovery hardening (P1-FIN-RR-01…04)

- **Status:** ACCEPTED (2026-12-24, financial P1 re-audit remediation;
  plan `docs/plans/2026-12-24-financial-p1-refund-retry-recovery.md`;
  instruction `P1-FIN-RR` (upload), baseline `main @ bc9afad`)
- **Context:** ADR-0034 closed the P1-RF-02 retry/recovery lifecycle, but the
  final financial re-audit surfaced four residual P1 findings in the same
  lane: lease fencing without compare-and-set (RR-01), a catch-all
  duplicate assumption over recovery-case persistence (RR-02), a recovery
  case lifecycle that could diverge from the refund's terminal state and be
  overwritten by late operators (RR-03), and provider resource identity
  that was only ever request-echoed, never response-verified (RR-04).
  This ADR records the hardening contracts; ADR-0034's decisions stand
  amended where noted.

## Decisions

### 1. P1-FIN-RR-01 — the lease is a fenced capability, never a bare flag

`RetryRefundOperation::releaseLease()` is now a **token-carrying
compare-and-set** (`RefundRepositoryInterface::releaseLeaseIfOwned`): ONE
conditional `UPDATE … WHERE id = :refund_id AND retry_lease_token =
:expected_token` that clears ONLY the two lease columns. A stale worker
(its lease expired and was reclaimed with a fresh token) changes ZERO rows
— the newer worker's lease, expiry, `retry_attempts`, `last_attempt_at`,
and the write-once `first_provider_request_at` stand untouched, and the
stale release is deliberately silent for the operator (the row is no longer
the stale worker's to mutate; an error would demand triage of a non-event).
The prior implementation overwrote all retry metadata from the worker's
pre-call snapshot by bare id — exactly the stale-worker stomp the audit
flagged.

`FinalizeRefundOperation::anchorUnresolved()` now carries the SAME fencing
as `finalize()` (`RetryClaimStale`, verified against the LOCKED row BEFORE
any movement anchor, audit row, or lease write) plus a movement-conflict
guard: a row that already carries movement X refuses a different non-empty
movement Y (`RefundCorrelationMismatch('movement-conflict')` → manual
review) instead of silently skipping the anchor. Webhook/manual callers
pass no lease token and never fence — an empty token is not a fencing
substitute. The `RetryClaimStale` catch answers honestly: a terminal row →
`already-closed`; a still-open row owned by the newer claim → typed
`already-in-progress` (never a false closed view of an open row).

**Evidence:** R11 (MySQL 8.4, real child processes): worker A claims +
holds, lease A expires (TTL simulated), worker B reclaims; A's stale
release, stale anchor, and its own concluding finalization all mutate
NOTHING (token B, expiry, attempts, movement, audit stand); B completes.

### 2. P1-FIN-RR-02 — a manual review exists only when its case row verifiably exists

`RetryRefundOperation::openManualReviewCase()` no longer treats ANY
`Throwable` as "the case already exists". The classification is
driver-specific and narrow (`Common\Persistence\UniqueKeyViolation`, shared
seam): MySQLi errno 1062 (never 1451/1452 FK, which share SQLSTATE 23000 —
the reason a SQLSTATE test is never sufficient) or SQLite's
`UNIQUE constraint failed: <table>.<column>` (DBPrefix-agnostic; the FK
shape never matches). A unique conflict is still not proof: the existing
row is re-read and its identity VERIFIED (refund id, refundRef,
transaction, order) and must still be OPEN — mismatch/resolved routes to
reconciliation through the typed `RecoveryCasePersistenceFailed`, never a
reported success.

The case row and its `payment.refund_recovery_opened` audit row commit in
ONE `AtomicTransaction` (an insert failure leaves no claimed audit; an
audit failure rolls the case back — SQLite integration evidence). New
audit actions: `payment.refund_recovery_duplicate_verified` (the verified
idempotent duplicate) and `payment.refund_recovery_persist_failed` (the
honest failure side; never an audit claiming an action that failed). The
CLI (`spark payment:retry-refund`) surfaces `RECOVERY CASE NOT CONFIRMED`
distinctly, exit 1.

### 3. P1-FIN-RR-03 — the case lifecycle converges with the refund, and the first decision is final

`FinalizeRefundOperation` owns the convergence (the one canonical
finalizer every entry point flows through — manual settle, webhook, retry,
recovery, manual resolution): a TERMINAL transition resolves the
operation's OPEN case in the SAME commit (`processed → processed`,
`rejected → rejected`; `approved`/unresolved postures keep it open). The
already-terminal no-op branch refuses a CONTRADICTING verdict
(`terminal-verdict-conflict`) and idempotently HEALS a legacy open case
whose committed verdict matches.

`RefundRecoveryCaseRepositoryInterface::resolveIfOpen()` is the
conditional compare-and-set: `UPDATE … WHERE id = :case_id AND status =
'open'` — zero affected rows re-reads and answers `idempotent` (same
resolution), `conflict` (different), or `missing`. Only the FIRST
committed decision wins; a committed decision's actor, evidence,
resolution, and timestamp are never overwritten.

`ResolveRefundManually` re-reads EVERY decision input under lock inside
ONE boundary (lock order: payment transaction → refund row → case row via
the new `lockForUpdate()`); the pre-transaction read only LOCATES the
candidate case id. Terminal decision policy: a matching operator verdict
is the idempotent already-resolved result (healing an open case with the
operator's stamps); a contradicting verdict is refused — the committed
terminal refund is never rewritten to follow a late operator.

**Evidence:** R12 (MySQL 8.4, the REAL command in independent processes):
two operators with conflicting decisions commit exactly ONE verdict —
refund and case agree, the winner's actor/evidence stand, the loser
receives the typed conflict, and a late same-decision replay duplicates no
audit or event.

### 4. P1-FIN-RR-04 — the provider response is the ONLY identity source

`PayPalPaymentGateway::refundResource()` parses the movement id from the
RESPONSE body (`id`) — the request path id is never echoed into
`RefundGatewayResource` (the historical tautology is closed): a response
answering a different id carries that ACTUAL id (the callers'
exact-match verification refuses it); a response without `id` fails
closed as the malformed-resource contract; `custom_id` stays null when the
response carries none (never substituted).

`RetryRefundOperation::recoverKnownMovement()` verifies STRICTLY before
any finalization write: the resource's ACTUAL movement id must equal the
row's recorded movement AND `custom_id` must equal the operation's OWN
`refundRef` EXACTLY — never null, never foreign, never an amount-only or
capture-only fallback. Any disagreement: no terminal state, no ledger
event, no movement marked verified — a durable manual case with safe
diagnostics owns the resolution.

`FinalizeRefund` carries `expectedCustomId` INTO the finalization
boundary: the finalizer refuses it unless it equals the row's OWN
`refundRef` (`custom-id-mismatch`) — a caller-asserted boolean is never
the contract. The webhook lane's resource-fallback identity check
(resource refund id vs movement id) becomes REAL, previously tautological;
webhook identity strictness is otherwise unchanged and un-weakened.

### 5. Lock order (unchanged, now fully closed over the case row)

Payment-transaction row → (webhook row when present) → refund row →
recovery-case row. Every lane locks the case row LAST (or reaches it by
conditional CAS at the end of its sequence) — no cycles. Provider HTTP
never inside a transaction; repository methods share the caller's
connection/transaction.

## Consequences

- No stale worker can release, anchor, or finalize another worker's claim
  (R11); no recovery case is reported open without a verifiably persisted
  row; no open case survives a terminal refund; the first operator
  decision is final (R12); no provider resource is finalized on an
  unverified identity.
- Repository contracts grew: `releaseLeaseIfOwned` (refunds),
  `lockForUpdate` + `resolveIfOpen` (recovery cases), and
  `FinalizeRefund.expectedCustomId` — additive, no breaking call shapes
  (named arguments throughout), no schema change (MIG-CLEAN-02 untouched;
  the schema-contract matrix was re-validated on `5bc1633`).
- The audit trail is honest by construction: failures audit as failures
  (`payment.refund_recovery_persist_failed`), duplicates as verified
  duplicates, resolutions as committed resolutions.

## Evidence

- **Final green run (`73d1d7a`, GitHub Actions `51598123423` SUCCESS):**
  migrations:gate inventory/pre/post PASSED; Tests 1593/7346 (25
  env-gated MySQL-only skips in the SQLite lane); Security 255/823;
  **MysqlConcurrency OK — 25 tests / 1240 assertions, ZERO skips on the
  mysql:8.4 service (R11 + R12 executed)**; composer audit exit 0; vite
  build ok. Schema Contract Matrix `51598123346` SUCCESS. Subsequent
  housekeeping commits stayed green (`d3e5e39` → `51598161033`, `f88ad08`
  → `51598188583`).
- **CI feedback the lane actually caught (two rounds, both turned into
  fixes):** round 1 — the R11/R12 audit assertions queried a nonexistent
  `entity_id` column (audit_logs keys are `target_type`/`target_id`);
  round 2 — R12 exposed that `resolveIfOpen` misread a FAILED update
  (zero affected rows with the case still open — the `resolved_by` users
  FK had killed the statement) as a 'conflict' verdict. The fix added the
  still-open guard (a database failure is never a resolution verdict) and
  real operator users in the lane.
- Batches: F `d476374` (RR-01), G `d3714ed` (RR-02), H `5bc1633`
  (RR-03), I `2c0a02e` (RR-04); see
  `docs/plans/2026-12-24-financial-p1-refund-retry-recovery.md` for the
  full batch ledger with every run URL.
