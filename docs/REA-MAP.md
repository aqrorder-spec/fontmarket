# REA-MAP — Reverse Engineering Analysis of the PRD

> Status: authoritative engineering map derived from `docs/PRD-v2.1.md` (PRD v2.0 reinforced by v2.1 guardrails).
> Method: full document reverse-engineering — every requirement ID, actor, state machine, entity, invariant, event, and open decision is inventoried and mapped to a module, phase, and test lane.
> Owner module for each table is authoritative (PRD §8.2); cross-module reads go through Application Query Contracts only (PRD §8.3).

---

## 1. Product summary (reverse-engineered)

Digital font marketplace, multi-vendor: creators publish font families, buyers search/filter, purchase with a single domestic payment gateway, and download master files only through entitlement-checked delivery. Modular monolith on CodeIgniter 4, server-rendered views + Vite, pragmatic DDD/CQRS, async domain events via transactional outbox.

## 2. Actor map (PRD §3)

| Actor | Role group (Shield) | Notes |
|---|---|---|
| Visitor | (none) | Public catalog read-only |
| Buyer | `buyer` | Default role on registration; any user can buy |
| Creator | `creator` | Same user may also be buyer; owns exactly one creator profile/store |
| Moderator | `moderator` | Product moderation queue |
| Finance Operator | `finance` | Ledger/refund/payout monitoring |
| Support Agent | (post-MVP) | Not an MVP role; keep group placeholder undefined (TBD) |
| Administrator | `admin` | Users, creators, taxonomy, settings, audit |
| System Worker | (process) | Queue workers, scheduler, reconciliation jobs |

Authorization principles: deny-by-default; role groups map to granular permissions; every object access verifies ownership (IDOR-safe); sensitive mutations require authoritative server-side check at use-case boundary (PRD §27.5).

## 3. Module inventory (18 modules, PRD §8.2)

| # | Module | MVP? | Owned tables (PRD §10) | Key contracts exposed to others |
|---|---|---|---|---|
| 1 | Identity | YES | `users` (Shield), `user_profiles`, `audit_logs`* | `ActorContext` build (shared kernel), UserQuery |
| 2 | Creator | YES | `creator_applications`, `creator_profiles`, `creator_stores`, `creator_payout_profiles` | CreatorPublicProfile query, Creator eligibility query |
| 3 | Catalog | YES | `products`, `product_versions`, `font_families`, `font_styles`, `font_metadata`, `categories`, `tags`, `product_category_map`, `product_tag_map`, `product_assets` (mapping) | PublishedProductQuery, ProductPricingQuery, ModerationQueue |
| 4 | Asset | YES | `assets`, `asset_versions`, `asset_upload_sessions`, `asset_scan_results` | ObjectStorageInterface, AssetMetadataQuery |
| 5 | Search | YES | (no own tables — DB search projection) `SearchIndexingPort` | SearchQuery |
| 6 | Cart | YES | `carts`, `cart_items` | CartReadQuery (scoped to buyer) |
| 7 | Checkout | YES | `checkout_sessions` | CheckoutSessionQuery, PlaceOrder command (→ Order) |
| 8 | Order | YES | `orders`, `order_items`, `order_status_histories` | OrderQuery (buyer-owned), OrderSnapshot for Finance |
| 9 | Payment | YES | `payment_attempts`, `payment_transactions`, `payment_webhook_events`, `refunds` | PaymentGatewayInterface |
| 10 | License | YES | `license_templates`, `license_snapshots`, `entitlements` | EntitlementQuery, LicenseOptionQuery |
| 11 | Delivery | YES | `download_grants`, `download_events` | DownloadGrantQuery |
| 12 | Finance | YES | `ledger_accounts`, `ledger_transactions`, `ledger_entries`, `commission_rules`, `creator_statements`, `payout_requests`, `payout_transactions`, `payout_reconciliation_items` | CreatorStatementQuery, LedgerWriter contract |
| 13 | Promotion | post-MVP | (`coupons`, `coupon_redemptions`) | — |
| 14 | Engagement | post-MVP | (`reviews`, `wishlists`, `wishlist_items`) | — |
| 15 | Notification | YES | `outbox_events`*, `notification_templates`, `notification_attempts` | OutboxInterface (all modules append events) |
| 16 | Analytics | YES | `analytics_events` | AnalyticsRecorder contract |
| 17 | Admin | YES | (operational views; `audit_logs`* + outbox ownership decisions below) | AuditWriterInterface |
| 18 | Settings | YES | `settings` (via codeigniter4/settings) | Typed SettingsService |

\* **Ownership decisions (ADR-0011/ADR-0012):** `audit_logs` is owned by **Admin** and written by other modules only through `Common\Contracts\AuditWriterInterface` (shared-kernel contract; Admin implements it; `NullAuditWriter` fallback until Admin lands); `outbox_events` is owned by **Notification** and appended through `Common\Contracts\OutboxInterface` (shared-kernel contract; Notification implements it; `NullOutbox` fallback until it lands). No module writes another module's tables directly (PRD §8.3).

## 4. Requirement ID inventory → module / phase / test lane

### 4.1 AUTH (Identity)
| ID | Requirement (condensed) | Test lane |
|---|---|---|
| AUTH-001 | Secure registration/login, no user-enumeration errors | feature |
| AUTH-002 | Email verification + password reset, expiring tokens | unit+feature |
| AUTH-003 | Session regeneration on login/privilege change | feature |
| AUTH-004 | Server-side role/permission on all sensitive endpoints | feature (negative) |
| AUTH-005 | Audit of sensitive auth events, no secrets in logs | unit |
| AUTH-006 | MFA for privileged accounts | feature (Shield) |

### 4.2 CRT (Creator)
CRT-001 application + decision history (unit/feature); CRT-002 store profile CRUD, unique slug (unit+feature); CRT-003 admin approve/reject/suspend with audit (feature negative: only authorized roles); CRT-004 ownership isolation — cross-creator access denied (feature IDOR); CRT-005 payout profile, sensitive data encrypted/tokenized (unit).

### 4.3 CAT (Catalog)
CAT-001 drafts invisible in public catalog (feature); CAT-002 multi-style families with ordering (unit); CAT-003 taxonomy/tag valid-values filter (unit); CAT-004 glyph/language metadata with recorded source (unit); CAT-005 editable specimen without touching master files (feature/JS progressive enhancement); CAT-006 license+price config → snapshot at checkout (integration); CAT-007 moderation workflow gating public visibility (feature); CAT-008 published-product version history (unit); CAT-009 related products only published (unit).

**Product status machine (PRD §6.3):**
```
draft → submitted → under_review → approved → published → archived
under_review → changes_requested → draft | submitted
under_review → rejected
published → suspended (moderator/admin)
suspended → under_review | published (authorized roles only)
```

### 4.4 SRC (Search)
SRC-001 published-only results; SRC-002 consistent indexed filters; SRC-003 deterministic sort + stable pagination; SRC-004 search analytics w/o PII retention; SRC-005 engine-swappable via `SearchIndexingPort`. MVP = MySQL FULLTEXT-backed adapter.

### 4.5 CHK (Cart/Checkout)
CHK-001 cart CRUD with product/license revalidation; CHK-002 server-side totals; CHK-003 immutable order snapshot (no post-create price change); CHK-004 idempotency key on checkout initiation (double-submit safe); CHK-005 **guest checkout = TBD — NOT implemented** (authenticated-only enforced; deviation policy recorded); CHK-006 idempotent cart-expiry cleanup job.

### 4.6 PAY (Order/Payment)
PAY-001 snapshot before gateway redirect; PAY-002 gateway behind `PaymentGatewayInterface`; PAY-003 webhook signature/status/amount/currency verification; PAY-004 idempotent webhook (duplicate → single business effect); PAY-005 attempts + safe raw event metadata (redacted); PAY-006 reconciliation process; PAY-007 refund as separate transaction + ledger adjustment.

**Order status machine:** `pending_payment → paid → fulfilled | completed`; `pending_payment → expired | cancelled | payment_failed`; `paid → partially_refunded | refunded | disputed`. Order and payment statuses are separate state machines.

### 4.7 LIC (License/Entitlement)
LIC-001 platform-approved license options (name, description, usage limits, price); LIC-002 selection snapshotted into order item; LIC-003 entitlement issued only after paid order (buyer, order item, product, asset version, license snapshot); LIC-004 purchase library shows own entitlements only; LIC-005 entitlement status changes recorded, history never deleted; LIC-006 verifiable license receipt (SHOULD).

### 4.8 STR (Storage/Delivery)
STR-001 private master storage; STR-002 server-generated opaque object keys; STR-003 controlled/presigned upload (SHOULD); STR-004 size+checksum+MIME/magic-bytes validation → quarantine/rejected; STR-005 multipart for large files (SHOULD — documented, adapter seam); STR-006 scanning before `ready`; STR-007 immutable version keys; STR-008 download = entitlement + policy check; STR-009 download event audit (entitlement, version, timestamp, result).

**Upload lifecycle:** `initiated → uploading → uploaded → quarantined → scanning → validated → ready`; fails: `uploading → failed`, `scanning → rejected`, `validated → rejected`.
**Download lifecycle:** `request → authenticate → authorize entitlement → evaluate policy → issue temporary access → record result`.

### 4.9 FIN (Finance)
FIN-001 commission computed at transaction time with config snapshot; FIN-002 per-creator statements isolated; FIN-003 finance view: gross/fee/refund/adjustment/payable/payout traceable; FIN-004 append-only ledger (corrections = reversal entries); FIN-005 payout request + approval workflow (SHOULD); FIN-006 payout reconciliation (SHOULD). Money = integer minor units + ISO currency code; **no floats**. Withholding/min-payout/reserve/KYC = TBD (DEC-011/014).

### 4.10 Guardrails (PRD §27 — v2.1 reinforcement)
- 27.1 server-side ownership: JS = presentation only; browser never computes price/permission/dataset filtering.
- 27.2 N+1 prevention: explicit selects, no relational queries in render/transform loops, JOIN/batch reads, bounded query counts, server-side pagination w/ page-size cap, sort allowlists; dashboard = aggregate/read projection.
- 27.3 render path side-effect free: `app/Views/admin/**` & `app/Views/storefront/**` render ViewModels only; no queries/storage/network in views/layout/cells.
- 27.4 storage isolation: storage ops only via use cases/`StoragePort`; render reads DB metadata only; presigned URLs only after download authorization; asset processing async via queue.
- 27.5 request-scoped RBAC: `ActorContext` built once per request; permission snapshot resolved once; no `can()` in row loops; authoritative check before sensitive commit; object-level authz; audit privileged actions.
- 27.6 view data contracts: explicit DTO/ViewModel in, admin and storefront separate.
- Acceptance criteria: PERF-DATA-01..05, STORAGE-RENDER-01..03, RBAC-REQ-01..04, FRONTEND-DATA-01..02 — encoded as architecture tests where automatable (static analysis of view files, query-count regression tests).

## 5. Business invariants (PRD §7 — numbered, verbatim source of truth)

1. Public catalog = `published` + not suspended + eligible creator + asset/metadata conditions.
2. Creator mutates only own resources.
3. Order items snapshot product/creator/license/price/currency/discount/fee/asset-version at transaction time.
4. Totals server-computed; client sends identifiers only.
5. Paid only after server-side provider verification.
6. Duplicate webhooks → no double entitlement/ledger.
7. Entitlement only after valid payment state + order commit.
8. Paid files inaccessible by knowing file ID/URL.
9. Refund = new transaction + separate ledger adjustment (history intact).
10. Payout ≤ payable after holds/refunds/reserves/previous payouts.
11. Fee/tax/license/price changes never mutate existing order snapshots.
12. All state transitions validate current state + actor permission.
13. Financial ops + privilege changes = audit events.
14. Queue jobs idempotent or dedup-guarded.
15. Guaranteed post-commit events via transactional outbox.

## 6. Domain events (PRD §8.4 + §6.12)

Domain events: CreatorApplicationSubmitted, CreatorApproved, ProductSubmittedForReview, ProductApproved, ProductPublished, AssetUploaded, AssetValidationPassed, OrderCreated, PaymentInitiated, PaymentSucceeded, PaymentFailed, OrderPaid, EntitlementGranted, DownloadRequested, DownloadCompleted, RefundApproved, RefundProcessed, PayoutRequested, PayoutCompleted.

Analytics events (minimum): catalog.product_viewed, catalog.search_performed, catalog.specimen_interacted, cart.item_added, checkout.started, payment.succeeded, payment.failed, order.fulfilled, delivery.download_requested, delivery.download_succeeded, delivery.download_failed, creator.product_submitted, moderation.product_approved, moderation.product_rejected.

Every event carries `event_id`, `occurred_at`, `actor_id?`, `correlation_id`, `source_module`, payload; schema versioned.

## 7. Open decisions (DEC register, PRD §22) — TBD discipline

| DEC | Item | Status in this codebase |
|---|---|---|
| DEC-001 brand name/domain | OPEN (TBD) | `Marketplace.siteName` default "FontMarket" as working title, clearly marked TBD |
| DEC-002 market/country | OPEN | config only |
| DEC-003 database | **PROPOSED MySQL 8.4** (ADR-0002, owner-approved baseline) | |
| DEC-004 frontend rendering | **PROPOSED CI4 Views + Vite** (ADR-0003) | |
| DEC-005 PHP runtime | **PROPOSED PHP 8.4** (ADR-0001) | |
| DEC-006 payment gateway MVP | OPEN | interface + fake/sandbox adapters; provider config-driven; **no business decision baked** |
| DEC-008 currency MVP | OPEN | currency carried per record; default currency setting TBD |
| DEC-009 guest checkout | OPEN | authenticated-only checkout enforced; guest path not implemented |
| DEC-010 commission model | OPEN | `commission_rules` config-driven; default rule = 0/TBD, no invented % |
| DEC-011 payout schedule/minimum/hold | OPEN | payout flow coded parameterized |
| DEC-012 refund & entitlement revocation | OPEN | refund/entitlement hooks parameterized; policy decision points marked |
| DEC-013 license taxonomy/terms | OPEN | `license_templates` data-driven; no invented business terms; seed only neutral technical placeholders? → **no seeds for license terms** |
| DEC-015 S3/CDN provider/region | PROPOSED AWS S3-compatible interface (ADR-0007); local adapter default for dev | |
| DEC-016 upload limits/file types | OPEN | conservative technical caps via config, marked TBD |
| DEC-017 queue backend | **PROPOSED database driver** (ADR-0004) | |
| DEC-018 search engine | PROPOSED DB FULLTEXT MVP (ADR-0009) | |
| DEC-019 preview policy | OPEN | public preview = image/derivative only; live specimen via subset only when creator opts in (field exists, default off) |

## 8. Route surface (PRD §11.2 pattern)

Public: `/` home, `/catalog/products`, `/catalog/products/{slug}`, `/catalog/categories`, `/creators/{slug}`.
Account: `/account`, `/account/orders`, `/account/library`, POST `/account/downloads/{entitlementId}`.
Creator: `/creator/dashboard`, `/creator/products` (+CRUD/submit), `/creator/assets/upload-intents`, `/creator/sales`.
Checkout: POST `/checkout/sessions`, POST `/checkout/sessions/{id}/confirm`.
Webhooks: POST `/webhooks/payments/{provider}` (CSRF-exempt, signature-verified).
Admin: `/admin` + moderation/finance/users/taxonomy/settings/audit.

Error contract: `{error: {code, message, request_id, errors[]}}`, no stack traces.

## 9. Test strategy mapping (PRD §18)

- unit: VOs, pricing, commission, state transitions, snapshot generation, entitlement rules, download limits, ledger invariants, webhook idempotency keys.
- integration: repositories + migrations, storage adapter (local fake), payment adapter (fake gateway), queue dispatch, settings persistence, search projection.
- feature: cross-buyer order isolation, cross-creator product isolation, draft invisibility, no-entitlement download denial, duplicate webhook safety, server-side totals (tampered client price ignored), role-gated moderation/payout, CSRF/rate-limit/validation.
- architecture: module boundary rules (no cross-module model/table access), views contain no queries/storage/network calls, controllers contain no SQL/state logic (static regex + deptrac-style checks).
- E2E (deferred to owner environment): PRD §18.4 journeys scripted but not executed here.

## 10. Query/performance engineering rules distilled (PRD §15 + §27.2)

- Explicit column projections; no `SELECT *` on known read paths.
- No relational query inside render/transform loops; JOIN or `WHERE IN` batch.
- Server-side pagination everywhere; page size cap (default 24, max 100); keyset for large feeds (MVP: OFFSET small pages only, documented).
- Sort allowlists per endpoint; deterministic tie-breakers (`id`).
- Index plan mirrors PRD §10.6: `(status, published_at)`, `(creator_id, status)`, `(buyer_id, created_at)`, `(order_id, status)` + FKs and unique constraints (slug, idempotency key, provider event id, external txn id).
- Money integer minor units; currency code on every money record.
