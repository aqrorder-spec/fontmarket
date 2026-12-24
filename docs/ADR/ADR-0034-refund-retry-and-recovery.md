# ADR-0034 — P1-RF-02 follow-up: refund retry & recovery (the ambiguous-outcome lifecycle)

- **Status:** ACCEPTED (2026-12-24, financial P1 follow-up — retry & recovery;
  plan `docs/plans/2026-12-24-financial-p1-refund-retry-recovery.md`; instruction
  `P1-RF-02-RETRY-REFUND-RECOVERY.md` (upload), baseline `main @ 0868b1d`)
- **Amended by:** ADR-0035 (2026-12-24, financial P1 remediation
  P1-FIN-RR-01…04) — the lease release became a token compare-and-set, the
  unresolved anchor gained fencing + a movement-conflict guard, the
  manual-case persistence became narrow/verified/atomic, the recovery case
  now converges with the refund's terminal state (conditional
  resolve-if-open + locked manual resolution), and the provider resource
  identity is response-parsed and strictly `custom_id === refundRef`. This
  ADR's decisions stand as amended; the hardening contracts and evidence
  live in ADR-0035.
- **Context:** ADR-0033 closed the amount-is-not-an-identity defect class: a
  refund operation is identified by its persisted `refundRef`, the provider key
  is the pure derivation `'refund-' . refundRef`, and webhook correlation is
  the exact identity ladder. What remained open was the AMBIGUOUS side of the
  lifecycle: a provider timeout, lost response, or worker crash left the
  reservation `requested`, and the ONLY recovery path was `ProcessRefund::handle()`
  — which mints a NEW `refundRef` and a NEW provider key. The exact operation
  that might already have succeeded at the provider could never be retried,
  reconciled, or closed; an operator had no surface to converge it; and there
  was no policy answering "may we replay the POST at all?" once the provider's
  idempotency retention might have lapsed.

## Decisions

1. **Four separated surfaces, one reservation (spec §1).** New refund creation
   (`ProcessRefund` — the buyer-facing, separately authorized, fresh-cap-checked
   operation), same-operation retry (`RetryRefundOperation` — replay/recover the
   SAME persisted reservation, never a row), provider-resource reconciliation
   (`ReconcileRefunds` — the open-scan walking the same state table), and manual
   resolution (`ResolveRefundManually` — the separately authorized operator
   disposition with actor + evidence). All four converge through ONE canonical
   finalizer; none may create a second reservation for one operation.

2. **The provider retention policy is a provider capability, never a rule of
   the domain (`RefundRetryPolicy`).** PayPal documents
   (developer.paypal.com/api/rest/requests/, checked 2026-12-24) that a
   captured-payment refund POST can be retried with the same
   `PayPal-Request-Id` "for up to 45 days". We replay only inside
   **45 − 5 = 40 days** of `first_provider_request_at` — the conservative
   margin means we never replay at the documented boundary. A provider without
   a documented retention policy (the fake adapter, any future adapter until
   its docs are verified) answers "automatic replay NOT guaranteed" (null):
   ambiguous outcomes route to resource-lookup / manual reconciliation instead
   of a blind POST. The window is measured from `first_provider_request_at`,
   committed with the reservation BEFORE the first outbound call and NEVER
   reset on retry (resetting would renew a possibly-lapsed provider window).
   Crash-after-persist-before-send expires the window conservatively EARLY —
   safe; the reverse is impossible.

3. **Why an unknown-outcome POST after expiry is forbidden.** After the
   provider's retention for the key has lapsed, a replay is NOT idempotent:
   the provider may create a SECOND movement for the same operation key — a
   double refund movement with one local identity and one Finance event. That
   is precisely the class ADR-0033 closed at the request layer, so it stays
   closed at the retry layer: past the safe window, an unknown movement ID has
   no safe mutating call at all. The path becomes a DURABLE manual
   reconciliation case (`refund_recovery_cases`, reason
   `retention_expired_unknown_movement`) with only safe references
   (refundRef, txn id, provider, capture, amount, currency, first/last attempt
   timestamps); the reservation stays open and keeps consuming the F-04 cap —
   never "probably nothing happened".

4. **Lease/claim + fencing (spec invariant 13).** The retry claim — an opaque
   lease token + a bounded expiry (`RetryRefundOperation::LEASE_TTL_MINUTES`,
   15 min) — is committed in a SHORT `AtomicTransaction` BEFORE provider I/O,
   under the F-04 anchor order (payment transaction row first, then the
   refund reservation row via the identity-locking `lockByReference()` seam).
   A second worker meeting a live lease answers typed `already-in-progress`
   with ZERO provider I/O. A lease survives process death; expiry allows
   reclaim with a FRESH token. The finalizer re-reads the canonical row under
   the F-04 lock and REFUSES a stale claimant (typed `RetryClaimStale`) when
   the row is still open and the stored token differs — a late old worker can
   never overwrite a newer claim or outcome. A TERMINAL row answers the
   committed no-op first: idempotence beats fencing (spec WP-1 #9). The
   transport-ambiguous arm releases the lease (a later retry may claim it); a
   definitive outcome clears it in the finalization commit.

5. **The canonical finalizer prevents duplicate Finance events
   (`FinalizeRefundOperation`).** `ProcessRefund::settle()`,
   `ProcessWebhook::applyRefundProcessed()`, retry, reconciliation, and
   manual resolution all delegate to ONE application-level finalizer enforcing:
   F-04 anchor ordering (payment transaction lock FIRST, then webhook row when
   present, then refund row); exact refundRef / movement / capture / amount /
   currency agreement before any transition; `requested|approved →
   processed|rejected` only; terminal rows answer the committed no-op; order
   mutation exactly once; the `finance.refund_processed` /
   `finance.refund_approved` outbox event AT MOST ONCE per operation (the
   outbox `source_key`/operation identity makes the duplicate a no-op by
   construction); audit + lease clear + state transition + outbox in the SAME
   `AtomicTransaction`. Because every lane converges through this single path,
   a webhook-vs-retry race (R7) produces exactly one transition, one order
   mutation, and one Finance event.

6. **The unmatched webhook arm is atomic (spec WP-5).** The no-local-anchor
   branch now runs its own small `AtomicTransaction`: webhook-row lock →
   re-check `processed_at` → disposition stamp + `payment.refund_unmatched`
   audit commit TOGETHER. An injected audit failure rolls the disposition
   back, so provider redelivery can resume (proved by test). The
   local-transaction anchor arm preserves the payment-transaction →
   webhook-event lock order. Duplicate delivery of a disposed row is a
   no-op with no second audit row.

7. **Provider status projection + fail-closed (`RefundGatewayResource`).**
   PayPal `GET /v2/payments/refunds/{id}` answers `id`, `custom_id`, the
   `links[rel=up]` capture, amount/currency, and the documented status
   vocabulary (`CANCELLED | FAILED | PENDING | COMPLETED`). Mapping is
   deliberate: `COMPLETED` → processed, `PENDING` → approved,
   `CANCELLED|FAILED` → rejected; ANY other status value is UNRESOLVED — the
   reservation stays open, never a rejection guess. A 200 response missing
   mandatory identity/amount/currency/status fields fails closed; 404 keeps
   `null` transport semantics but is treated as unknown, never proof of
   non-existence.

8. **Legacy open reservations (spec §3.3).** Rows created before the metadata
   column existed are backfilled `first_provider_request_at = created_at`
   (the EARLIEST possible request timestamp) by the migration — never
   migration-time "now" (that would renew possibly-lapsed provider windows).
   Legacy rows therefore age out of the safe replay window conservatively.

9. **Persistence (spec WP-7).** Retry/lease metadata lives ON the `refunds`
   row (`first_provider_request_at`, `retry_attempts`, `last_attempt_at`,
   `retry_lease_expires_at`, `retry_lease_token`) — it is the 1:1 operational
   state of the operation, and the F-04 boundary already locks/reads that row;
   no second table needed for it. The durable manual-reconciliation outcome is
   a NEW `refund_recovery_cases` table (UNIQUE `refund_id`, one case per
   operation, append-only resolution history) — operator-visible query surface,
   never raw-log archaeology. Migration
   `2026-12-24-180000_RefundRetryRecoveryMetadata.php` is additive with a
   deterministic down migration; `scripts/database/schema-contract.json`,
   the migration inventory test, teardown tables, and the MIG-CLEAN-02 gate
   manifest were updated (`413f834` — the first CI round caught the unlisted
   table; the gate now knows `refund_recovery_cases`). MySQL 8.4 + MariaDB
   11.4 schema matrix green (`51570421075`). Refund rows are never deleted;
   retry metadata is operational state, not a financial movement.

10. **Currency/resource fail-closed guards (spec WP-6).**
    `RecordRefundAdjustment` checks the event currency against the immutable
    order snapshot currency BEFORE any anchor work and against the allocation
    anchor currency on replay — mismatch is HELD
    (`finance.refund_adjustment_held_currency_mismatch`): no ledger entry, no
    anchor create/advance. The webhook resource-lookup fallback validates the
    resource refund ID against the webhook movement ID and compares custom ID,
    capture, amount, currency — a contradictory resource is unmatched
    (`resource-contradictory`), never accepted because the amount happens to
    agree. No DB transaction is ever held across provider I/O; provider
    payloads and credentials stay out of logs/audit (safe opaque IDs, reason
    codes, timestamps only).

11. **No scheduler edits.** The three commands are documented opt-in surfaces
    (`payment:retry-refund <refundRef>`, `payment:reconcile-refunds
    [--limit N] [--dry-run]`, `payment:resolve-refund <refundRef>
    --decision=... --evidence=... --by=...`); `app/Config/Tasks.php` is
    deliberately untouched — the repository owner wires any schedule
    (the module never edits the shared file, consistent with PAY-006).

## Consequences

- An ambiguous refund outcome is now always either converged (replay within
  the safe window / GET-recovery of a known movement) or VISIBLE (a durable
  manual case) — never silently open, never a blind second POST, never a
  second reservation.
- The F-04 cap invariant holds through ambiguity: a non-rejected reservation
  keeps consuming the captured amount (R8), so concurrent operations can
  never over-refund a capture.
- One more provider seam (`RefundRetryPolicy::forProvider`) answers per
  provider; a future adapter with documented retention joins by declaring
  itself there — verified against its own docs, not assumed.
- Live PayPal sandbox evidence remains owner-side (EXTERNAL-INTEGRATION-PLAN);
  the cURL fake-server lane is labeled MOCK protocol evidence.

## Evidence

- **Local (static PHP 8.4 bulk, SQLite):** payment unit lane 219 tests / 887
  assertions; full `Tests` 1555 / 7181 (23 env-gated MySQL-only skips — MySQL
  concurrency is CI evidence, never reported from local skips); `Security`
  255 / 823.
- **CI (GitHub Actions, all GREEN):** Batch A `0bea2d8` (run `51567454104`
  + matrix `51567454246` FAILED — the MIG-CLEAN-02 gate-manifest gap,
  diagnosed; fix `413f834` → run `51570421068` + matrix `51570421075`
  GREEN). Batch B `a029098` → run `51570686743` GREEN. Batches C+D
  `161a793` → run `51572097110` GREEN. Batch E `8d84d58` (MySQL
  concurrency R5–R10 + the three operational commands + this ADR) → run
  `51577797366` FAILED (the MySQL lane teardown had not learned
  `refund_recovery_cases` — the R8 durable case blocked the `refunds`
  delete, stale rows poisoned later teardowns and S1's reconcile scan);
  CI-feedback round `07a5657` (teardown child-first fix, same ordering
  the SQLite fixture already used) → run `51578907047` GREEN: Tests
  1555/7181, Security 255/823, **MysqlConcurrency OK (23 tests, 1050
  assertions — R5–R10 executed, not skipped, on the mysql:8.4 service)**,
  migrations:gate inventory/pre/post PASSED, composer audit exit 0,
  vite build ok. No schema change in batch E → no matrix rerun (schema
  validated at `413f834`, matrix `51570421075`).
- **MySQL 8.4 concurrency (CI `mysql:8.4` service):** suite grows 17 → 23
  tests with R5 (two concurrent retries, one outbound owner), R6 (lost
  response → same-key replay, same deterministic movement, one event), R7
  (webhook vs retry race → one finalization), R8 (expired window + unknown
  movement → manual case, no POST, cap preserved), R9 (known-movement
  GET-recovery, one finalization), R10 (unmatched no-anchor duplicate → one
  disposition + one audit row). R1–R4′ (cap + exact-identity regressions)
  re-run in the same suite.
