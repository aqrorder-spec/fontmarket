# PK/FK AUDIT NOTE — Batch DEMO-LIVE-01 (read-only, zero migration paths)

**Mandat berdiri:** audit PK/FK setiap kali bekerja dengan migration. Batch ini
**tidak menyentuh migration apa pun** (read-only audit), posture utuh.

**Repo:** aqrorder-spec/fontmarket @ main (clone 2026-12-30) — 43 file migrasi
module, 75 tabel total (64 module-owned + vendor), kontrak schema v5.

## Ringkasan posture

- **Tabel tanpa PK: NOL.** 62 tabel pakai `id BIGINT UNSIGNED AUTO_INCREMENT`;
  2 tabel map pakai composite PK natural (`product_category_map`,
  `product_tag_map` = `(product_id, category/tag_id)`).
- **FK: 98** (floor gate `MIN_FOREIGN_KEYS = 72` di `spark migrations:gate`;
  EXPECTED_TABLES=75, MIN_UNIQUE_INDEXES=40). Tidak ada satu pun `ON DELETE
  CASCADE` — delete default RESTRICT/NO ACTION (kebijakan konservatif, jejak
  data finansial tidak pernah terhapus berantai).
- **Pair-type rule:** `users.id` (Shield vendor) = `INT(11) UNSIGNED`, maka
  semua ±40 kolom FK ke users memakai INT(11) match; `audit_logs.actor_id`
  sengaja **BIGINT tanpa FK** (menghindari mismatch tipe + polymorphic target).
- **19 nullable FK** — semuanya semantic (decided_by, approved_by, order_id di
  checkout sebelum order dibuat, asset_version_id di entitlement saat produk
  belum punya upload, dll).
- **15 tabel tanpa FK by design:** root/lookup (font_families, categories,
  tags, license_templates, collections, coupons, commission_rules,
  notification_templates) + decoupling sadar: `audit_logs` (polymorphic),
  `analytics_events` (append-only sink), `outbox_events` (aggregate_id string,
  ADR-0011), `payment_webhook_events` (log provider), `asset_cleanup_jobs` +
  `asset_object_intents` (evidence outlive rows).
- **Late-added FK (technical debt terkontrol):** `checkout_sessions.order_id`
  (raw SQL — CI4 Forge tak punya ALTER FK), `AddMissingForeignKeys` untuk
  asset_upload_sessions + creator_applications dengan orphan-preflight.
- **Enforcement:** `scripts/database/schema-contract.{php,json}` mem-pin blob
  SHA-1 tiap migrasi + assert schema hidup (628 kolom, 64 PK, 63 unique index,
  98 FK, 54 index, `known_gaps: []`); workflow dual-engine MySQL 8.4 +
  MariaDB 11.4; CI run 52757807721 SUCCESS.

## Inconsistency minor (catatan, bukan temuan P0/P1)

- Map tables tidak konsisten: category/tag map pakai composite PK natural,
  sedangkan `collection_products` & `wishlist_items` pakai surrogate `id` +
  UNIQUE pair. Keduanya valid; konsistensi internal bisa jadi catatan owner.
- Status disimpan VARCHAR (validasi `TransitionGuard` di PHP, schema bebas
  ENUM/CHECK — keputusan arsitektur sadar, portabel lintas engine).

## Relevansi ke demo

Demo statis tidak menyentuh database; vocabulary status di demo disalin dari
enum PHP asli: OrderStatus (`pending_payment, paid, fulfilled, refunded,
completed, expired, cancelled, payment_failed, disputed, partially_refunded`),
ProductStatus (`draft, submitted, under_review, changes_requested, approved,
published, suspended, rejected, archived`), EntitlementStatus
(`active, revoked`), CheckoutSessionStatus (`initiated, confirmed, completed,
abandoned, failed`), PaymentAttemptStatus (`initiated, redirected, succeeded,
failed, expired, cancelled`), PayoutRequestStatus (`requested, approved,
rejected, processed, failed`).

**Verdict: posture PK/FK SEHAT — tidak ada temuan blocking; batch ini zero
migration paths, tidak ada perubahan schema.**
