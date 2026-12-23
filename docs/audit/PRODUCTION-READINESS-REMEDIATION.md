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

### Wave 3 & 4 — PENDING (recorded, plan §Batch 3+) — unchanged
* **Status:** PENDING — Wave 3 (TXN-001 helper 3-state + transisi atomik: PAY-001..006, CHK-001, ORD-001, FIN-001/003, OUT-001, CRT-001, AUTH-001, DEL-001, MKT-001, CART-001, SET/CAT/CART batch, NOT-002, dan lainnya per audit §Wave 3) dan Wave 4 (PAY-005 capture + mock PayPal, harness MinIO/ClamAV/Mailpit, matriks MySQL/MariaDB penuh) dijalankan pada sesi lanjutan sesuai urutan remediasi audit.
