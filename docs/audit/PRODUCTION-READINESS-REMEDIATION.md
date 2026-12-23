# Production-Readiness Remediation Ledger — audit `a9d1743c` execution

Execution of `prompt_audit_repositori_production_readiness.md` (REA + Superpowers pipeline).
Plan: `docs/plans/2026-12-23-production-readiness-remediation.md`. Statuses: **REMEDIATED (CI-pending)** /
**REMEDIATED (CI-green)** / **PENDING (wave N)**. REA verification = each finding re-confirmed against
source at `a9d1743c` before remediation.

---

### PAY-004 — Fake payment default + `dev-secret` under production
* **Severity:** P0 | **Kategori:** Security | **Status:** REMEDIATED (batch 1)
* **Lokasi:** `modules/Payment/Config/PaymentRules.php:21,41-46`; `FakePaymentGateway.php:216-223`; `app/Common/Boot/ProductionPostureGuard.php`
* **REA konfirmasi:** provider default `fake` pada env kosong di semua environment; guard hanya memeriksa storage/scanner; secret fallback `dev-secret` publik.
* **Perbaikan:** (1) guard memeriksa provider pembayaran — `fake` di production = pelanggaran **non-acknowledgable** (ACK env hanya untuk deferral storage/scanner, bukan uang); (2) `PaymentRules::provider()` gagal tertutup di production bila provider kosong; (3) `FakePaymentGateway::secret()` lempar exception di production bila secret tak diatur — `dev-secret` hanya berlaku di luar production. Fake tetap tersedia penuh untuk `testing`/`development`.
* **Acceptance:** unit test ketiga lapisan (guard/PaymentRules/gateway) + production boot dengan ACK=1 tetap melempar bila provider=fake.

### PAY-007 — Sandbox routes terbuka di production
* **Severity:** P0 | **Kategori:** Security/Routing | **Status:** REMEDIATED (batch 1)
* **Lokasi:** `modules/Payment/Config/Routes.php:37-40` (grup terdaftar tanpa syarat); `app/Config/Filters.php:84` (CSRF exempt `webhooks/*`)
* **Perbaikan:** grup `webhooks/fake` hanya diregistrasi saat environment != production (route collection-time check) → 404 di production.
* **Acceptance:** feature test — sandbox routes 404 pada environment production; tetap hidup di testing lane (feature-test lane lama tetap hijau).

### CI-GATE-001 — Silent migration gate failure
* **Severity:** P1 | **Kategori:** CI/Release gate | **Status:** REMEDIATED (batch 1)
* **Lokasi:** `.github/workflows/ci.yml` (pipa `| tee` tanpa pipefail); `app/Commands/MigrationsGateCommand.php` (EXPECTED_TABLES 64, tanpa 4 tabel Engagement)
* **REA konfirmasi:** run 51123412658 hijau padahal `migrations:gate post` melaporkan `unexpected tables: review_reports, reviews, wishlist_items, wishlists`.
* **Perbaikan:** `set -o pipefail` pada setiap step berpipa (gate inventory/pre, migrate --all, gate post, migrate:status) + patch `patches/patch-migrations-gate.diff` dari paket contract-matrix (EXPECTED_TABLES 64→68).
* **Acceptance:** workflow lint + gate post hijau structural pada CI berikutnya (kini blocking).

### Paket Schema Contract Matrix — aplikasi + workflow dual-engine
* **Severity:** — | **Kategori:** Audit tooling | **Status:** REMEDIATED (batch 1)
* **Lokasi:** baru — `scripts/database/*`, `tests/run-schema-contract-fixtures.php`, `.github/workflows/schema-contract-matrix.yml`, docs di `docs/audit/SCHEMA-CONTRACT-MATRIX/`
* **Bukti:** statis (fixtures + `--check-only`) hijau lokal; live MySQL 8.4 + MariaDB 11.4 + parity dijalankan oleh workflow additive pada push batch 1 (bukti run dicatat di PROGRESS).

### FIN-SCHEMA-001 — Duplikasi akun platform (NULL bypass UNIQUE)
* **Severity:** P1 | **Kategori:** Data integrity/Schema | **Status:** REMEDIATED (batch 2) — local green; CI-pending
* **Lokasi:** `modules/Finance/Database/Migrations/2026-12-18-110000_CreateFinanceTables.php:107-126`; `DatabaseLedgerAccountRepository::findOrCreatePlatformAccount()`
* **Perbaikan:** kolom `ledger_accounts.account_key` NOT NULL + UNIQUE (platform:{currency} / creator:{id}:{currency}); repo menulis kunci; preflight duplikat gagalkan migrasi (insiden rekonsiliasi, bukan data yang disembunyikan).
* **Acceptance:** integration test menolak baris platform kedua untuk mata uang sama.

### FIN-SCHEMA-002 — Ledger tanpa anchor sumber bisnis
* **Severity:** P1 | **Kategori:** Data integrity/Schema | **Status:** REMEDIATED (batch 2)
* **Lokasi:** `ledger_transactions` (UNIQUE hanya `txn_ref`); writer `appendTransaction`
* **Perbaikan:** kolom `source_key` VARCHAR(96) NULL + UNIQUE nullable — derivasi per kind (order_settlement:{order_id}, refund_adjustment:{refund_ref}, payout:{payout_ref}, reversal:{sumber}); baris `adjustment` manual tetap NULL; duplicate-key → baca ulang baris existing (idempoten).
* **Acceptance:** integration test — settlement kedua untuk order yang sama ditolak fisik.

### FIN-SCHEMA-003 — payout_transactions tanpa UNIQUE payout_request_id
* **Severity:** P1 | **Kategori:** Concurrency/Schema | **Status:** REMEDIATED (batch 2)
* **Perbaikan:** UNIQUE eksplisit (nama + urutan create-first/drop-plain-key driver-aware, pola settlement-invariants); preflight duplikat.

### DB-PAY-001 — Provider IDs un-namespaced
* **Severity:** P1/P2 | **Kategori:** Data integrity/Schema | **Status:** REMEDIATED (batch 2)
* **Lokasi:** `payment_webhook_events` UNIQUE `provider_event_id` tunggal; `payment_transactions` UNIQUE `provider_txn_id` tanpa kolom `provider`
* **Perbaikan:** composite UNIQUE `(provider, provider_event_id)`; kolom `payment_transactions.provider` (backfill join ke `payment_attempts.provider`) + composite UNIQUE `(provider, provider_txn_id)` menggantikan unique tunggal; kode (repo `findByProviderEventId` sudah komposit) kini sejajar dengan skema.

### DB-MIG-001 — Rollback taxonomy menghapus tabel
* **Severity:** P2 | **Kategori:** Schema/Migration | **Status:** REMEDIATED (batch 2)
* **Lokasi:** `2026-12-20-163000_AddTaxonomyMapIndexes.php:42-46`
* **Perbaikan:** `down()` hanya menjatuhkan dua indeks yang dibuat `up()` (driver-aware), tidak lagi `dropTable`. Kontrak fingerprint di-regen secara disengaja; `up()` tidak berubah (skema identik).

### DB-FK-001/002 — FK hilang (asset_upload_sessions.asset_version_id; creator_applications.decided_by)
* **Severity:** P2 | **Kategori:** Schema | **Status:** REMEDIATED (batch 2)
* **Perbaikan:** migrasi maju: FK nullable `asset_version_id → asset_versions.id`; `decided_by` INT unsigned diselaraskan dengan `users.id` lalu FK; staging uji diperbarui agar baris reviewer bertitik-anchored.

### ASSET-VAL-001/002 — OTF CFF ditolak; WebP FourCC tak diverifikasi
* **Severity:** P2 | **Kategori:** Business logic | **Status:** REMEDIATED (batch 2)
* **Perbaikan:** `otf` menerima `OTTO` (0x4F54544F) di samping `00010000`; webp diverifikasi FourCC `WEBP` pada offset 8..11 setelah prefix RIFF.

### Wave 3 — REMEDIATED (batch 3, ADR-0029; local green — CI-pending)

* **TXN-001 (P1, Core/Finance):** `Common\Tx\AtomicTransaction` + `TransactionFailure` — the session-19 three-valued-commit protocol generalized (refused begin typed; silent `transStatus()` failures never commit; refused/ambiguous commits typed; effects-phase failures keep the ORIGINAL domain exception after rollback). Applied to ConfirmCheckout, PlaceOrder, MutateOrderStatus, ProcessRefund (both movements), ProcessWebhook (failed + refund lanes), ProcessPayout, DecideApplication. Lane: `tests/unit/Common/Tx/AtomicTransactionTest.php` (8 tests / 25 assertions).
* **PAY-001 (P1, Checkout/Payment):** the payment idempotency key is the SESSION's initiation key — a confirm retry replays the SAME payment attempt, never a second provider session for one order (PayPal-Request-Id stable too). Regression lane locked in `ConfirmCheckoutTest`.
* **PAY-002 (P1, Payment/Refund):** cumulative-refund bound as a reservation model (SUM over non-rejected refunds vs the unrefunded remainder, both refund writers) + `refunds.provider` (backfilled from the parent transaction) with composite UNIQUE `(provider, provider_refund_id)` — the physical double-refund backstop. Migration `2026-12-23-131000_RefundProviderNamespacing.php` (preflight fail-loud, reversible); contract manifest regenerated (33 fingerprints / 543 columns / 53 unique assertions).
* **PAY-003 (P1, Payment/Webhook):** the `payment_failed` lane takes the attempt-row `FOR UPDATE` + canonical re-read inside the AtomicTransaction boundary — a racing delivery that already applied the failure closes processed with zero second writes; a racing settlement wins and the failure records only.
* **PAY-006 (P1, Payment/Webhook):** the intake catch-path RE-CHECKS `processed_at` after the duplicate-key re-read; the failed/refund lanes take the webhook-row lock (`lockForUpdate`) and re-check the disposition under it; the refund lane resolves movement replays by the composite anchor before the bound check. Five race lanes over lock-hook fakes in `ProcessWebhookTest`.
* **CHK-001 / ORD-001 (P1, Checkout/Order):** `updateStatus` became a compare-and-set (expected source status in the WHERE, affected-rows checked, false → typed transition failure) — checkout sessions, orders, callers ConfirmCheckout/AbandonCheckout/ExpireCheckoutSessions/MutateOrderStatus. Drift lanes in the repository integration tests.
* **FIN-001 / FIN-003 (P1, Finance/Payout):** ProcessPayout locks the payout-request row, re-runs its guard on the canonical post-lock state, writes status conditionally, and appends the outbox event + audit INSIDE the boundary (the pre-wave-3 append-after-commit could leak `finance.payout_completed` for a rolled-back payout). Failure-injection + race lanes: `ProcessPayoutSerializationTest`. ApprovePayout carries the same CAS.
* **OUT-001 (P1, Notification/Outbox):** `markProcessing` → `claim` — conditional on the row still being due; a lost claim skips the row this pass (claim-skip lanes in `OutboxProcessorTest`).
* **CRT-001 (P1, Creator):** `DecideApplication` locks the application row, re-asserts the transition on the canonical post-lock state, writes conditionally — two parallel decisions cannot both land. Drift lane in `CreatorApplicationDecisionAuthzTest`.
* **AUTH-001 (P1, Identity):** `markConsumed` is a conditional `WHERE consumed_at IS NULL` — exactly one of two parallel one-time-token requests lands the consumption (ResetPassword/VerifyEmail treat false as unusable). Lane: `IdentityTokenAtomicConsumptionTest`.
* **DEL-001 (P1, Delivery):** `markRedeemed`/`markExpired` conditional on `status='issued'` — a redemption is never double-applied nor overwritten by the lazy expiry; RedeemGrant re-reads and surfaces the typed failure on a lost claim.
* **MKT-001 (P1, Promotion):** the redemption recorder is the CLAIM — coupon row lock + LOCKING counts (`ForUpdate` variants reading the latest committed ledger, not the REPEATABLE READ snapshot) inside the confirm boundary; `CouponExhausted` → buyer-safe `CouponNoLongerValid`. Lanes: `CouponClaimTest` + the confirm exhaustion lane.
* **CART-001 (P1, Cart):** `deleteOlderThan` re-selects the still-stale ids INSIDE the transaction and the DELETE statements carry the cutoff predicate — a cart refreshed between scan and delete survives. Drift lane in `DatabaseCartRepositoryTest`.
* **Status:** REMEDIATED (CI-green) — local gate green (Tests 1356/5430 + Security 241/746 + fixtures + `--check-only` PASS on the SQLite lane); CI evidence: main CI run `51385549960` @ `9aba09c` (Tests 1356/5431 + Security 241/746 + the MySQL 8.4 concurrency suite 5/517 green — incl. the S4 duplicate-webhook lane asserting the NEW clean-duplicate close) + Schema Contract Matrix run `51380590898` @ `b00fca3` success (same schema/repository code; the two later commits touched test-harness files only, outside the matrix path filters). Two honest intermediate failing runs kept as history (51380590865: the CI-only settle_child wrapper lacked the new lockForUpdate seam; 51383346690: the S4 lane's pre-wave-3 expectation).

### Wave 4 — PENDING (recorded, plan §Batch 4) — unchanged
* **Status:** PENDING — Wave 4 (PAY-005 capture + mock PayPal HTTP lane, harness MinIO/ClamAV/Mailpit drills, matriks MySQL/MariaDB penuh — sudah terpasang lewat workflow schema-contract-matrix) dijalankan pada sesi lanjutan. SET/CAT/CART batch residual (SET-001, CAT-001 cache invalidation miss, NOT-002 raw HTML preview) + P2/operational items tetap per urutan audit.
