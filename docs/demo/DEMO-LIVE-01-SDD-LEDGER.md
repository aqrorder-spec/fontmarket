# SDD LEDGER — Session Batch DEMO-LIVE-01 (Demo Dev Live Website)

**Format mengikuti konvensi ledger repo fontmarket** (docs/SDD_LEDGER.md):
setiap batch = satu row; RED-first bila ada lane uji; bukti first-hand dicatat
verbat- im; register owner-side tidak pernah ditutup agent-side tanpa bukti.

| Field | Value |
|---|---|
| Batch ID | DEMO-LIVE-01 |
| Tanggal | 2026-12-30 |
| Jenis | Demo artifact (zero production code/schema/workflow paths) |
| Repo | aqrorder-spec/fontmarket @ main (clone 2026-12-30, head 58ad311) |
| Migration paths | ZERO (mandat: audit PK/FK read-only, tidak ada perubahan schema) |
| Credentials | Tidak ada yang diinventarisasi/diubah; PAT user dipakai hanya untuk push branch `demo/live-site` sesuai instruksi #5 |

## Decisions (DEC-DEMO-*)

| ID | Keputusan | Alasan |
|---|---|---|
| DEC-DEMO-001 | Demo = static interactive replica (1 file HTML), bukan CI4 app yang dijalankan | Runtime ZCode Sites: Node 24/Python 3.12, tidak ada PHP/MySQL — PRD §1.1 stack CI4 tidak bisa jalan di sana; demo harus tetap faithful pada UI/terminologi |
| DEC-DEMO-002 | Design tokens disalin persis dari `resources/css/app.css` (--fm-*) | Replica, bukan redesain; memudahkan perbandingan visual vs implementasi nyata |
| DEC-DEMO-003 | Hash routing dengan path yang mirror route nyata (#/catalog/products dsb.) | Menunjukkan struktur route §11.2 tanpa server-side routing |
| DEC-DEMO-004 | Semua flow menulis ke state JS in-memory (cart/order/moderasi), tanpa localStorage | Demo ringan; refresh = reset ke seed state (dijelaskan di banner) |
| DEC-DEMO-005 | Push hasil batch ke branch `demo/live-site` (bukan main) | Non-destruktif; main punya konvensi commit yang ketat milik owner |

## Evidence log (first-hand)

- Clone repo `aqrorder-spec/fontmarket` sukses; head `58ad311` (docs pm-rider-01).
- 67 view PHP di `app/Views/` (storefront/account/creator/admin/layouts) — dibaca
  first-hand: layouts/public, layouts/admin, catalog/index, catalog/detail,
  cart/view, checkout/session, payment/sandbox, library/index, search/filters,
  admin/dashboard, admin/catalog/moderation, creator/sales.
- `resources/css/app.css` (122 baris, --fm-* tokens), `app.js` (tabs/modal/flash),
  `specimen.js` (CAT-005 interactive specimen + §6.12 beacon).
- Routes: `app/Config/Routes.php` — aggregator eksplisit 18 modul, auto-route
  OFF, `/healthz`, fallback 404 storefront.
- CI status repo (dari pesan commit + GITHUB-PRD-CODE-COMPARISON.md): CI
  52757807661 SUCCESS — Tests 2383/10496 + 66 env-skips, Security 278/881,
  MysqlConcurrency 66/2727 (MySQL 8.4.10), Schema Contract Matrix SUCCESS.

## Verification evidence (first-hand, 2026-12-30)

- Build: `demo/fontmarket-demo.html` — 160.5 KB, 2642 baris, self-contained
  (0 dependency eksternal, 0 image/font fetch; system fonts), 221 esc() calls.
- JS syntax: `node --check` PASS; hook check (banner/specimen/routes) PASS.
- Smoke test headless (agent-browser) — SEMUA PASS, 0 console error / page error:
  - Specimen CAT-005: text input → preview ter-update (beacon §6.12 tercatat).
  - Buyer flow: add-to-cart (license Webfont) → checkout → coupon WELCOME10
    (10% diterapkan) → confirm order → payment sandbox "Simulate success" →
    entitlement terbit di Library → download grant modal (TTL 300s, grant ref).
  - CHK-004 idempotency: double-confirm diblokir; PAY-004 replay-pay diblokir.
  - Moderasi: creator create draft "Bayu Serif" → submit → moderator pickup →
    approve → creator publish → produk muncul di storefront (11 → 12 kartu).
  - Settings: platformFeePercent 12.5% → checkout menghitung fee USD 14.69
    dari subtotal 117.50 → total 132.19 (propagasi live).
  - Finance: ledger double-entry 3 row/order (gross/commission/payable),
    reconciliation matched; audit viewer merekam semua mutasi.
  - Maintenance mode ON → storefront "We'll be right back", admin tetap up; OFF
    → storefront kembali.
  - 404 fallback bekerja; 38 route di-sweep tanpa error JS.
- Performa: DOMContentLoaded 96ms (file://); live URL TTFB ~118ms, HTTP 200,
  165.232 bytes.
- Deploy: `zcode-site check` → `{"status":"live","httpStatus":200}`; deploy
  SUCCESS → **https://fontmarket-demo-uv86.zai-ai.site** (siteId
  2138271455562072064, deployment 2138271991174557696). Catatan: percobaan
  pertama memakai `python3 -m http.server` gagal WARMUP (CAExited) — diganti
  static-server.mjs (Node) sesuai template skill; redeploy sukses.
- Visual audit (screenshot 9 view: storefront, detail, search, admin dashboard,
  moderation, analytics, mobile storefront, mobile cart, live): estetika minimal
  sesuai token repo (--fm-brand #2451d8, radius 10px, card grid, badge, tabel),
  responsive wrap OK di 390px.

## Change log

| Waktu | Entri |
|---|---|
| 2026-12-30 | Batch dibuka: SPEC, PLAN, SDD ledger ini; REA mapping repo; 2 agent inventaris (routes/seeds/branding + PK/FK migrations) berjalan |
| 2026-12-30 | Audit agent selesai: route map lengkap 18 modul + permission matrix + settings catalog; PK/FK audit (75 tabel, 98 FK, 0 tabel tanpa PK, posture sehat — catatan minor: inkonsistensi PK map-table) |
| 2026-12-30 | Demo dibangun (9 file src → 1 file build 160.5KB); smoke test semua flow PASS; deploy live sukses; branch `demo/live-site` di-push |

## Status batch: CLOSED (agent-side)

Semua deliverable batch tercapai. Register owner-side repo TIDAK disentuh
(F14/PD-02/03/04, PRODUCTION_GAPS, MOM-01..08, DEC-006/008/010/011/014, ADR-0027,
AUTH-006/IDN-03 tetap OPEN sesuai ledger repo).
