# Domain Discovery — Content / Blog (register row D05)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 05) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

No Content/Blog domain exists anywhere in the tree at audited SHA 88d0ffd (full: `88d0ffd9e1ec44a12dd5ff7852bed1f93ef501fc`). The only 28-module root set is the 18 roots under `modules/` (Admin, Analytics, Asset, Cart, Catalog, Checkout, Creator, Delivery, Engagement, Finance, Identity, License, Notification, Order, Payment, Promotion, Search, Settings) — `modules/Content` does not exist, no `content`/`blog` route file is registered in `app/Config/Routes.php:36-44`, no article/landing-page migration or table exists, and the controls CNT-001/CNT-002 (SSOT §2, line 117) have zero code hits. Everything that superficially matches (HTML `<article>` tags in storefront views, product `slug`/`published_at`/SEO-ish detail views, `SpecimenController`) is owned by the Catalog domain and is explicitly NOT the Content domain (WO §4.1: "Catalog descriptions or static views are not a Content module"). This matches the recorded evidence: `docs/audit/MODULE-28-MASTER-INVENTORY.md` §2 row 5 `NO MODULE ROOT FOUND` and `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` row D05 (`OWNER_DECISION_REQUIRED`, `NO_ROOT`).

## 2. Evidence searched

| Search / artifact | Pattern or path | Hits (genuine) |
|---|---|---|
| grep php code | `\bblog\b\|article\|landing[-_ ]?page\|type[-_ ]?specimen\|editorial` over `app/ modules/ tests/` | 20 — all HTML `<article>` tags in `app/Views/storefront/catalog/*.php`, `app/Views/storefront/wishlists/view.php`, `app/Views/creator/assets/upload.php` + framework comments `app/Config/View.php:76-78`, `app/Config/Routing.php:132,142` |
| grep code | `CNT-001\|CNT-002\|ContentSanitizer` over `app/ modules/ tests/ .github/` | 0 |
| grep code | `seo\|meta_description\|canonical\|sitemap` | views only (`app/Views/storefront/catalog/detail.php`, `app/Views/layouts/public.php`); `sitemap` = 0 |
| grep migrations | `slug` / `published_at` in `modules/*/Database/Migrations/` | Catalog only (`CreateCatalogTables.php:55,79,341`; `CreateCollections.php:49,76`) |
| find | `modules/*Content*`, `app/Views/storefront/pages/`, content migrations | no module dir; `app/Views/storefront/pages/` contains only `404.php`, `maintenance.php`; no content migration |
| routes | `app/Config/Routes.php` + 18 `modules/*/Config/Routes.php` | no blog/article/content route; `/` registered by Catalog (comment `app/Config/Routes.php:16`) |
| tests | `ls tests/feature/Modules/` | 18 module dirs; no Content |
| scheduler | `app/Config/Tasks.php` | no content/publishing task |
| permissions | `app/Common/Authorization/Permissions.php` (26 constants) | no `content.*` constant |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owning module | Why it is / is NOT the domain |
|---|---|---|---|
| Product `slug` UNIQUE, `published_at`, status enum incl. `published` | `modules/Catalog/Database/Migrations/2026-12-18-020000_CreateCatalogTables.php:55,79,330,341` | Catalog | Catalog publishing state machine for products — not editorial articles/pages |
| Admin-curated collections (`slug` UNIQUE, "showcase groups") | `modules/Catalog/Database/Migrations/2026-12-20-162000_CreateCollections.php:13,49,76` | Catalog | Curation of products, not authored content |
| Product specimen rendering | `modules/Catalog/Presentation/SpecimenController.php` | Catalog | Font specimen tool, not a specimen editorial showcase article |
| SEO-ish head tags on product detail | `app/Views/storefront/catalog/detail.php` | Catalog | Per-product metadata; no SEO content entity |
| Cache-aside namespaces | `app/Common/Cache/CacheNamespaces.php` | shared kernel | No content namespace exists; only catalog/analytics etc. |
| Static pages | `app/Views/storefront/pages/404.php`, `maintenance.php` | app shell | Error/maintenance views, not a page CMS |

SSOT control table:

| Control | Status | Evidence |
|---|---|---|
| CNT-001 (strict HTML sanitizer anti-XSS, unique slug validation, deterministic `published_at <= NOW()` publishing) | ABSENT | grep `CNT-001\|ContentSanitizer` = 0; no content table/route; no sanitizer class anywhere (`grep -rniE "sanitiz"` returns only Search term normalization / Payment webhook / Asset validation files, none content) |
| CNT-002 (cache invalidation on update/unpublish of content pages) | ABSENT | no content cache namespace in `app/Common/Cache/CacheNamespaces.php`; no content write path exists |
| SSOT §12 row 5 gate (sanitization, slug, scheduled publishing, cache invalidation) | ABSENT | same searches |

## 4. Proposed bounded responsibilities and non-responsibilities

- Responsibilities (PROPOSED): article/type-specimen-showcase/landing-page aggregates; slug uniqueness; HTML sanitization; draft→scheduled→published→unpublished lifecycle; SEO metadata; media references (via Asset contract); public page cache invalidation; revision history; editorial roles.
- Non-responsibilities (PROPOSED): product descriptions/specimens/collections (Catalog), email template HTML (Notification), storefront layout views (ADR-0013), comment/review UGC (Engagement).

## 5. Dependencies and allowed direction

PROPOSED: Content → shared kernel (`Common\Cache\CacheAside`, `Common\Contracts\{AuditWriterInterface,OutboxInterface}`, `Common\Authorization`), Content → Asset (media references via existing Asset contract), Content ← Settings (feature flags). Catalog/Engagement may read published-content via a read contract only. Never the reverse.

## 6. Candidate aggregates / entities / state machines

- `Article` (aggregate root) with `Slug` VO, `SanitizedHtml` VO, `SeoMetadata` VO, `MediaRef[]`.
- Lifecycle (PROPOSED): `draft → scheduled → published → unpublished → archived`; publishing gate `published_at <= NOW()` per CNT-001 wording (SSOT line 117).
- Revision entity (append-only) if owner approves revisions.

## 7. Candidate commands / queries / events / contracts

- Commands: `CreateArticle`, `UpdateArticle`, `SchedulePublication`, `PublishArticle`, `UnpublishArticle`.
- Queries: `GetPublishedArticleBySlug`, `ListPublishedArticles`.
- Events: `ArticlePublished`, `ArticleUnpublished` (PROPOSED names; must ride the existing `Common\Contracts\OutboxInterface::append` — `app/Common/Contracts/OutboxInterface.php:25` — owned by Notification's `outbox_events` table; reuse existing event base `Common\Events\DomainEvent` with `eventName(): string` at `app/Common/Events/DomainEvent.php:28`). No existing content event to reuse; nearest existing outbox event examples: `modules/Catalog/Domain/Events/ProductPublished.php`.
- Contracts: reuse `Common\Cache\CacheAside` namespace invalidation pattern (new `content.pages` namespace PROPOSED).

## 8. Persistence ownership, migrations, constraints

- PROPOSED tables: `articles` (PK bigint per ADR-0008, UNIQUE(slug), FK author identity, `status`, `published_at`, `sanitized_html` MEDIUMTEXT, seo JSON), `article_revisions` (FK article_id), `article_media_refs` (FK asset_version via Asset's public contract).
- Existing tables that must NOT be duplicated: `catalog_products`, `catalog_families`/styles, `collections` (`modules/Catalog/Database/Migrations/2026-12-18-020000_CreateCatalogTables.php`, `2026-12-20-162000_CreateCollections.php`), `notification_templates` (`modules/Notification/Database/Migrations/2026-12-18-120000_CreateNotificationTables.php`). New migrations must pass `app/Commands/MigrationsGateCommand.php` inventory (`app/Common/Migrations/MigrationInventory.php`).

## 9. Authorization, scope, abuse controls, audit, retention

- Existing permission file: `app/Common/Authorization/Permissions.php` — 26 constants (lines 17-60); NO `content.*` constant exists. PROPOSED new constants: `content.articles.manage`, `content.articles.publish`.
- Audit: reuse `Common\Contracts\AuditWriterInterface::record(action, targetType, targetId, context)` (`app/Common/Contracts/AuditWriterInterface.php:27-32`), implementation `modules/Admin/Infrastructure/Audit/DatabaseAuditWriter.php`, binding `modules/Admin/Config/Services.php:97-99`. Audit write for publish/unpublish would be NEW usage, contract reused.
- Abuse controls (PROPOSED, policy-gated): sanitizer allowlist, slug collision handling, embed/media allowlist. Retention/takedown: no code exists (`grep -rni retention` code hits are analytics pruning `app/Config/Tasks.php:72` and Payment idempotency-window comments only) — NEW, owner policy required.

## 10. User-facing / admin workflows and failure states

Editorial authoring → schedule → auto-publish (`published_at <= NOW()`); unpublish → immediate cache invalidation (CNT-002). Failure states (PROPOSED): slug collision 409; sanitizer rejection 422; publish-before-schedule 422; cache invalidation after commit only (rollback must never drop a live entry, per `CacheNamespaces.php` header discipline).

## 11. Business decisions needed

| Policy | DEC reference |
|---|---|
| Editorial roles, content lifecycle, publication/review policy, SEO ownership, takedown/retention, allowed embed/media policy | recorded as unnumbered "Content/editorial policy" in `docs/audit/MODULE-28-MASTER-INVENTORY.md` §5; no DEC id exists — PROPOSED new `DEC-021` (Content editorial & publication policy) |

## 12. MVP / post-MVP recommendation

Recorded CONFLICT first: SSOT §11/§12 (lines 701-753) declares all 28 modules mandatory with release gate `CI-GATE-001`, while `docs/PRD-v2.2.md` §4.1 (lines 191-237) contains NO Content/Blog MVP item, §4.2 does not list it either, and `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` row D05 records `OWNER_DECISION_REQUIRED` ("no PRD §4.1/§4.2/§4.3 or ADR scope record; the SSOT §12 lists it among the 28 mandatory modules"). Recommendation (PROPOSED, not a decision): treat as owner-decision-gated; the demo/live-site posture can ship without it because `/` is already the published-products landing (`app/Config/Routes.php:16`); build only after DEC-021 approval. `owner approval status: NOT GRANTED`.

## 13. Test strategy

Unit: sanitizer allowlist/denylist, slug VO, lifecycle guards. DB integration: UNIQUE(slug) collision, `up/down` migration parity (`DB-MIG-001`), revision append-only. Cross-module: cache invalidation via CacheAside; outbox event delivery. Security: stored-XSS fixtures (`<script>`, `onerror`) per SSOT §10 item 4; author-scoped edits (IDOR). Concurrency: parallel publish/unpublish conditional updates. Browser smoke: `GET /blog` renders sanitized article (SSOT §11 smoke 1 analog).

## 14. DO NOT IMPLEMENT

- No editorial policy exists — do not invent publishing rules, retention, or embed allowlists (unapproved policies).
- Do NOT reuse catalog product slug/status machinery as the content lifecycle (Catalog-owned).
- Do NOT put article storage into `collections` or product description fields.
- Do NOT create a fake `modules/Content` root of placeholders (WO §5.1).

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — the tree contains zero Content/Blog code (CNT-001/002 ABSENT), the SSOT declares the module mandatory while no PRD §4/ADR scope record exists, and editorial policy is an unnumbered owner decision, so nothing may be built without owner approval.
