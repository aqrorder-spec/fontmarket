# SPEC — FontMarket Demo Dev Live Website (Batch: DEMO-LIVE-01)

**Date:** 2026-12-30
**Repo audited:** https://github.com/aqrorder-spec/fontmarket (branch `main`, head cloned 2026-12-30)
**Status:** IN PROGRESS
**Owner decision needed:** none (demo artifact, no production code touched)

---

## 1. Goal

Bangun **demo dev live website** untuk project FontMarket yang bisa dibuka publik
(sebagai tautan yang bisa dibagikan) dan dideliver sebagai file statis mandiri.
Demo mereplikasi pengalaman nyata aplikasi (storefront + akun buyer + dashboard
creator + dashboard admin) berdasarkan **implementasi nyata di repo**, bukan
improvisasi desain.

## 2. Context hasil REA (ringkas)

- Backend: CodeIgniter 4.7 modular monolith, PHP 8.4, MySQL 8.4 — 18 modul di
  `modules/` (Identity, Creator, Catalog, Search, Cart, Order, Checkout,
  Payment, Delivery, Finance, License, Asset, Engagement, Promotion, Analytics,
  Notification, Admin, Settings).
- Frontend nyata: server-rendered views di `app/Views/` (67 file) + CSS token
  `resources/css/app.css` (`--fm-*` tokens) + progressive enhancement JS
  (`app.js` tabs/modal/flash, `specimen.js` CAT-005 interactive specimen).
- 897→2383 test suite, CI GitHub Actions green (Tests 2383/10496, Security
  278/881, MysqlConcurrency 66/2727 pada head 6d45b61).
- Runtime demo (ZCode Sites): Node 24/Python 3.12 saja — **tidak ada PHP/MySQL**,
  jadi aplikasi CI4 asli tidak bisa dijalankan di sana. Demo = **static interactive
  replica** dengan data seed yang realistis.

## 3. Scope demo (in)

**Storefront (publik)**
- `/` landing = katalog font published (FM-ST-01)
- Browse katalog dengan filter kategori (CAT-003), pagination
- Product detail: styles table, **interactive specimen** (text/size/line-height/
  align — CAT-005), metadata glyph/language, lisensi + add-to-cart (FM-ST-02),
  wishlist (FM-ST-07), related products
- Search dengan filter tipografi (SRC-001/002)
- Collections, creator store page
- Auth pages (login/register/verify/forgot/reset) — visual only

**Buyer account**
- Cart (quantity/remove/inactive-item warning — CHK-001)
- Checkout confirm → order → payment sandbox → paid
- Purchase library + entitlements + downloads history (LIC-004)
- Orders list & detail, wishlist manager

**Creator dashboard**
- Sales & payable + payout request (FIN-003/004)
- Products + status moderasi (draft/submitted/under_review/published)
- Creator application flow (CRT-001/002)

**Admin dashboard**
- Umbrella dashboard dengan permission tiles (ADM)
- Moderation queue: pickup → approve/reject/request-changes (CAT-007)
- Creator applications, coupons, finance overview/payouts/reconciliation,
  audit viewer, users monitor, analytics, settings

**Demo-only extras**
- Banner "demo mode" yang jelas + halaman about yang menjelaskan ini replika
  dari repo nyata (dengan link repo, angka CI, dan peta 18 modul)

## 4. Out of scope

- Menjalankan PHP/MySQL nyata (tidak didukung runtime demo)
- Menyentuh kode produksi repo (zero code/schema/workflow paths)
- Login nyata/credential — semua sesi demo disimulasikan client-side

## 5. Design & data contract

- **Design tokens:** persis `resources/css/app.css` (`--fm-ink #1c232e`,
  `--fm-brand #2451d8`, `--fm-accent #0f9d6f`, radius 10px, dst.) — replica,
  bukan redesain.
- **Terminologi & status:** persis vocab PRD/repo (`draft → submitted →
  under_review → approved → published → archived`, order `pending_payment →
  paid → fulfilled/completed`, dsb.).
- **Routes:** mirror path nyata (`/catalog/products`, `/cart`, `/account/library`,
  `/creator/sales`, `/admin/moderation/products`, ...) via hash routing.
- **Data demo:** nama font/foundry/kategori/lisensi mengikuti seeder repo
  (hasil inventaris agent; fallback: data sintetis bertipografi nyata).
- **Money:** minor units integer, format `number_format(x/100, 2)` (ADR-0010).
- Self-contained: 1 file `index.html` (CSS/JS inline, tanpa dependency eksternal),
  responsif, aksesibel (focus-visible, aria pada nav/modal).

## 6. Verification plan

1. `zcode-site check` → `{"status":"live","httpStatus":200}`
2. Smoke test semua route demo via agent-browser (navigasi + snapshot)
3. Visual audit (VLM) screenshot vs referensi token desain
4. Deploy live → URL publik menjawab 200

## 7. Deliverables

- Live URL (ZCode Sites)
- `fontmarket-demo.html` (file statis mandiri) via DeliverFiles
- Docs: SPEC (ini), PLAN, SDD_LEDGER entry, REA-MAP, PK/FK audit note
- Push branch `demo/live-site` ke repo (demo + docs) memakai PAT user
