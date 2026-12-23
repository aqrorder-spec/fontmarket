# ADR-0028 — Finance/payment idempotency schema anchors (audit wave 2)

- **Status:** ACCEPTED (2026-12-23, audit `a9d1743c` remediation — FIN-SCHEMA-001/002/003, DB-PAY-001, DB-MIG-001, DB-FK-001/002, ASSET-VAL-001/002)
- **Context:** the audit + the schema-contract matrix both flag that the financial idempotency guarantees
  live only in application-level find-then-insert code; the schema does not physically back them:
  duplicate platform ledger accounts per currency are invisible to the UNIQUE index (NULL `creator_id`),
  `ledger_transactions` anchors only the synthetic `txn_ref`, `payout_transactions.payout_request_id` is
  a plain index, provider event/txn ids are unique GLOBALLY instead of per provider, two FK anchors are
  missing, the taxonomy index migration's rollback DROPS the mapping tables, and the validator rejects
  valid OTF CFF files while accepting anything RIFF-prefixed as WebP.

## Decisions

1. **Forward migrations + preflights, never rewriting applied migrations.** Every schema correction is a
   new dated migration; data preflights fail loudly on pre-existing duplicates (a double-settlement /
   duplicate-platform-account is a reconciliation incident to resolve first — same posture as the
   session-19 settlement invariants note). Rollback paths are provided for every change.
2. **`ledger_accounts.account_key` (FIN-SCHEMA-001):** derived non-null key `platform:{currency}` /
   `creator:{id}:{currency}` + UNIQUE — the platform singleton per currency becomes physically
   guaranteed (MySQL UNIQUE ignores NULL rows; the domain-side guard becomes the fast path, the index
   the race backstop). Derivation lives on the domain entity (`LedgerAccount::accountKey()`), written by
   the repository insert.
3. **`ledger_transactions.source_key` (FIN-SCHEMA-002):** derived nullable key `{kind}:{source}` where
   source = order_id | refund_ref | payout_ref (first non-null), NULL for manual `adjustment` rows —
   UNIQUE over the nullable column gives per-business-fact physical idempotency exactly where the
   application guards (`findByOrderAndKind` / `findByRefAndKind`) already assume it. Derivation:
   `LedgerTransaction::sourceKey()`; written by `appendTransaction`.
4. **`payout_transactions` UNIQUE `payout_request_id` (FIN-SCHEMA-003):** explicit name, created before
   the legacy plain key drops (MySQL errno-1553 FK-cover discipline, settlement-invariants pattern).
5. **Provider namespacing (DB-PAY-001):** `payment_webhook_events` UNIQUE `(provider, provider_event_id)`
   and `payment_transactions` UNIQUE `(provider, provider_txn_id)` — the latter gains a `provider`
   column backfilled from `payment_attempts.provider` (the attempt row already pins the provider).
   The previous GLOBAL uniques were over-strict across providers and un-namespaced for one provider.
   The repository lookup signature becomes provider-aware (`findByProviderTxnId(provider, txnId)`) so
   code and schema agree.
6. **Missing FKs (DB-FK-001/002):** `asset_upload_sessions.asset_version_id → asset_versions.id`
   (nullable FK) and `creator_applications.decided_by` aligned to INT unsigned + FK → `users.id`
   (BIGINT vs INT FK is rejected by MySQL; the column was mis-typed from the start). Orphan preflights
   fail loudly.
7. **Taxonomy rollback fix (DB-MIG-001):** `AddTaxonomyMapIndexes::down()` now drops ONLY the two
   indexes `up()` created (driver-aware, existence-checked) — never the mapping tables. `up()` is
   byte-identical; the contract fingerprint regen is the deliberate, documented review of the file.
8. **Asset validation (ASSET-VAL-001/002):** `otf` accepts `OTTO` (0x4F54544F, CFF outlines) alongside
   `00010000`; WebP requires the `WEBP` FourCC at offset 8..11 in addition to the `RIFF` prefix
   (spec-conformant, both drivers of the validator rule set).
9. **Contract manifest is the review gate:** adding/editing migrations requires the deliberate
   manifest update (new fingerprints, new columns/keys, known-gaps closure) — the exact_workflow fails
   closed on unreviewed migration edits.

## Consequences

- Racing workers now collide on physical unique indexes instead of duplicating financial rows; the
  commands keep their fast-path find-then-insert guards (and remain responsible for translating the
  duplicate-key error into the domain idempotency answer where they already do).
- Composite provider uniques slightly relax the old global txn-id uniqueness (the same provider txn id
  under two providers is now legal — it always was two different real-world transactions).
- `payment_transactions` inserts MUST now carry provider (entity + writers updated; staging fakes too).
- The known-gaps table in the contract manifest drops to zero; the fixtures runner guards the MariaDB
  default-value normalizers added with the matrix (batch-1 CI finding).

## Compliance

- Audit remediation order wave 2; every acceptance criterion (integration lanes: duplicate platform
  account rejected, second settlement for one order rejected, double payout row rejected, composite
  provider uniques, orphan FK rejection, OTTO/WebP validation) is test-backed on the SQLite lane and the
  dual-engine contract workflow.
