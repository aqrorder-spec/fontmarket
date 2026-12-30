# REA-MAP — FontMarket Reverse Engineering Architecture Map

**Metode:** REA (Reverse Engineering Everything) — inspeksi first-hand repo
`aqrorder-spec/fontmarket` @ main (clone 2026-12-30, head `58ad311`), dokumen
upload (PRD v2/v2.1/v2.2, arsitektur 28 modul, operating-mode architecture,
3 paket audit), dan GitHub API. Tanggal: 2026-12-30.

## 1. Layer arsitektur (as-built)

```
GitHub aqrorder-spec/fontmarket (main)
├── app/                    # CI4 app shell
│   ├── Config/             # Autoload (16+ modul PSR-4), Routes (aggregator
│   │                       #   eksplisit, auto-route OFF), Modules, Migrations
│   ├── Views/              # 67 view PHP — PUSAT frontend (server-rendered)
│   │   ├── layouts/        # public.php (header/nav/footer) + admin.php (minimal)
│   │   ├── storefront/     # catalog, search, collections, creator_store,
│   │   │                   #   payment/sandbox, wishlists, pages/{404,maintenance}
│   │   ├── account/        # cart, checkout, orders, library, downloads,
│   │   │                   #   wishlists, profile
│   │   ├── creator/        # apply, store, products, assets, sales, payout
│   │   ├── admin/          # admin/{dashboard,users,audit}, analytics,
│   │   │                   #   catalog/{moderation,collections,taxonomy,versions},
│   │   │                   #   finance/{overview,payouts,reconciliation},
│   │   │                   #   licenses, notifications, promotions, settings,
│   │   │                   #   engagement/reviews, creator_applications
│   │   └── errors/
│   ├── Controllers/, Models/, Filters/, Helpers/, Libraries/, Commands/
│   └── Common/functions.php  # site_name() → Settings service → env fallback
├── modules/                # 18 modul DDD (Domain/Application/Infrastructure/
│                           #   Config; masing-masing Routes.php + Migrations)
│   Identity Creator Catalog Search Cart Order Checkout Payment Finance
│   License Asset Delivery Engagement Promotion Analytics Notification
│   Admin Settings (+ Common/ authorization terbagi bersama)
├── resources/              # css/app.css (design tokens --fm-*),
│                           # js/app.js (tabs/modal/flash), js/specimen.js (CAT-005)
├── public/                 # index.php + .htaccess (Vite build → assets)
├── tests/                  # 2383 test + Security 278 + MysqlConcurrency 66
├── docs/                   # PROGRESS, MEMORY, SDD_LEDGER, plans/, audit docs
├── deploy/                 # deployment scripts repo
└── .github/workflows/      # CI: migrate → PHPUnit → Security → MySQL
                            #   concurrency → frontend build → schema matrix
```

## 2. Modul ↔ halaman view ↔ route (mapping utama)

| Area | Route nyata (dari Routes.php + views) | View | Modul |
|---|---|---|---|
| Landing | `/` (registrasi oleh Catalog module — FM-ST-01) | storefront/catalog/index | Catalog |
| Browse | `/catalog/products[?category=]` | catalog/index | Catalog |
| Detail | `/catalog/products/{slug}` | catalog/detail | Catalog |
| Kategori | `/catalog/categories` | catalog/index (categoriesOnly) | Catalog |
| Koleksi | `/catalog/collections[/{slug}]` | catalog/collections | Catalog |
| Search | `/search` (+filters) | search/results + partials/filters | Search |
| Creator store | `/creators/{slug}` (storefront) | storefront/creator_store | Creator |
| Auth | `/login /register /verify /forgot /reset /logout` | auth/* | Identity |
| Cart | `/cart` (+ POST /cart/items, update, remove, clear) | account/cart/view | Cart |
| Checkout | `/checkout` (+ session) | account/checkout/{confirm_form,session} | Checkout |
| Payment sandbox | sandbox hosted-page stand-in | storefront/payment/sandbox | Payment |
| Orders | `/account/orders[/{number}]` | account/orders/* | Order |
| Library | `/account/library[/{id}]` (+receipt) | account/library/* | License/Delivery |
| Wishlist | `/account/wishlists` (+add-for-product) | account/wishlists | Engagement |
| Creator apply | `/creator/apply` | creator/apply | Creator |
| Creator products | `/creator/products[...]` | creator/products/* | Catalog+Creator |
| Creator sales | `/creator/sales` (+payouts POST) | creator/sales/index | Finance |
| Admin dashboard | `/admin` (tiles per permission) | admin/admin/dashboard | Admin |
| Moderation | `/admin/moderation/products[.../{id}/...]` | admin/catalog/moderation | Catalog+Admin |
| Creator apps | `/admin/creators/applications` | admin/creator_applications | Creator+Admin |
| Coupons | `/admin/promotions/coupons...` | admin/promotions/* | Promotion |
| Finance | `/admin/finance/{overview,payouts,reconciliation}` | admin/finance/* | Finance |
| Audit | admin audit viewer | admin/admin/audit | Admin |
| Users | admin users monitor | admin/admin/users | Admin |
| Analytics | `/admin/analytics...` | admin/analytics/* | Analytics |
| Settings | `/admin/settings` | admin/settings/index | Settings |
| Health | `/healthz` (200 ok, internal) | — | — |

## 3. Design system (dari resources/css/app.css — verbatim)

Tokens: `--fm-ink #1c232e`, `--fm-ink-soft #55606e`, `--fm-line #e3e7ee`,
`--fm-bg #ffffff`, `--fm-bg-soft #f6f8fb`, `--fm-brand #2451d8`,
`--fm-brand-soft #eef2ff`, `--fm-accent #0f9d6f`, `--fm-danger #c23b3b`,
radius 10px, shadow lembut, font system-ui, mono ui-monospace.
Komponen: `.fm-container` (1080px), `.fm-card` grid auto-fill 210px,
`.fm-btn{,--ghost,--danger}`, `.fm-badge{,--ok,--warn,--bad}`, `.fm-table`,
`.fm-form`, `.fm-flash{--ok,--error}`, `.fm-empty` (dashed), `.fm-specimen`
+ controls, `.fm-pagination`, `.fm-money` (tabular-nums), modal/tabs via
`data-fm-*` hooks, `:focus-visible` outline.

## 4. Status vocabulary (PRD v2.2 + views)

- **Produk:** `draft → submitted → under_review → approved → published → archived`;
  cabang `under_review → changes_requested|rejected`, `published → suspended`.
- **Order:** `pending_payment → paid → fulfilled/completed`; `expired`,
  `cancelled`, `payment_failed`, `partially_refunded/refunded`, `disputed`.
- **Entitlement:** `active | revoked` (label Active/Revoked).
- **Checkout session:** initiated/confirmed/abandoned/failed/completed + window
  expiry; payment status terpisah dari order status.

## 5. Kontrak keamanan yang tampak di UI (untuk demo faithful)

- Add-to-cart mengirim **identifier + quantity saja** (FM-ST-02) — harga
  di-resolve server-side; tampilan harga display-only.
- Specimen interaktif client-side murni (CAT-005) + beacon analitik
  best-effort (§6.12).
- CSRF `csrf_input()` di semua POST form (demo: dijelaskan, tidak disimulasikan
  penuh).
- Permission tiles admin (deny-by-default): tile hanya render jika permission
  dimiliki (moderasi `moderation.products.decide/suspend`, finance
  `finance.ledger.read`, users `users.manage`, audit).
- esc() di semua output dinamis (demo: helper esc() di JS juga).

## 6. Angka CI (bukti first-hand dari pesan commit head)

- Head `58ad311` = docs closure PM-RIDER-01; code head `6d45b61`:
  CI 52757807661 SUCCESS — Tests **2383/10496** (+66 env-skips, zero failure),
  Security **278/881**, MysqlConcurrency **66/2727** (MySQL 8.4.10),
  Schema Contract Matrix 52757807721 SUCCESS (zero schema paths).
- Riwayat: commit log menunjukkan disiplin RED-first, ledger, dan mandat
  "zero migration paths; PK/FK posture untouched".

## 7. Yang TIDAK ada (untuk jujur dalam demo)

- ZIP `zai-fontmarket` di upload = skeleton CI4 appstarter polos (2 controller
  default, 0 migrasi, 0 seed) — bukan implementasi. Implementasi nyata =
  repo GitHub.
- Frontend admin masih minimal (bukan dashboard kaya grafik) — demo
  mereplikasi gaya minimal ini, dengan penambahan visual yang JELAS ditandai
  sebagai demo-only.
