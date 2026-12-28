# Batch Plan — PM-AUD-03: Per-Module Deep Audit — Catalog + Search (the discovery pair; the series' rows 2/3)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** prepared on the user's "sambil menunggu ci prepare task selanjutnya yang masih open sesuai workflow (REA -> superpowers)" — the recorded sequencing's next installment after PM2-REM-01 (master inventory §10.3: "the per-module series' deeper rows 2/3/4/25"); executed on the next "lanjut".
**Baseline:** `8031d96` (the local RED-first mandate push; its own CI + Docs Audit Sync pair verified at the poll's close this session).
**Scope split (recommendation, order unchanged):** the recorded group "rows 2/3/4/25" is 212 source files — 2.6× the PM-AUD-02 pair (80). Split by coupling, not by size alone: **PM-AUD-03 = Catalog (115 files) + Search (17)** — Search owns no table; it is a FULLTEXT read projection over Catalog's `products` (SRC-005 port), so the two are one read path — and **PM-AUD-04 = Engagement (57) + Analytics (23)** — the post-purchase pair (reviews/wishlists + the event recorder). The PM1/PM2 batches proved ~80-file batches keep the full-matrix read first-hand; a 212-file read would degrade to skimming.

## 1. Batch nature

- **READ-ONLY deep audit** of both module roots at the baseline: every route → validation → application command → domain invariant → repository SQL → migration → test mapping read first-hand. Catalog is the largest module in the tree (24 commands, 9 repositories, 44 routes, 4 migrations); Search is 17 files (1 query, 1 adapter, 1 projection, 3 routes). Findings become remediation work items (the separate code-carrying batch class per the standing mandate — PM3-REM-01 if findings warrant), never in-batch edits.
- **Docs-only paths:** `docs/**` (this plan, one deliverable under `docs/audit/PER-MODULE/`, the master inventory §10.4 append, PROGRESS/SDD_LEDGER/MEMORY rows).
- **PK/FK audit (the standing mandate):** Catalog's four migrations read first-hand — `020000_CreateCatalogTables` (keys precede their tables: categories UNIQUE slug · tags UNIQUE slug · font_styles KEY(font_family_id, sort_order) + FK · font_metadata UNIQUE(font_family_id) + FK · **products** UNIQUE slug, UNIQUE font_family_id (one product per family), KEY(creator_id, status), KEY(status, published_at), FK creator_id + font_family_id, and the `products_search_ft` FULLTEXT index over exactly `(display_name, short_description, full_description)` — MySQL-only raw DDL · product_category_map / product_tag_map FK pairs · product_versions UNIQUE(product_id, version) + FK product_id + FK changed_by), `022000_CreateProductLicenseOptions` (UNIQUE(product_id, license_template_id) + 2 FKs — the chain Cart/Checkout/issuance consume), `162000_CreateCollections` (UNIQUE slug; `collection_products` UNIQUE(collection_id, product_id) + 2 FKs), `163000_AddTaxonomyMapIndexes` (category_id / tag_id keys). Search owns **zero** tables — its posture IS Catalog's; the one thing to pin is that the adapter's MATCH column list ≡ the FULLTEXT index columns. Zero migration paths changed.
- **The local-first mandate (docs/MEMORY.md, 2026-12-28):** this batch changes no code, so there is nothing to RED locally — CI is the docs-only confirmation. The mandate binds the FOLLOW-UP: any PM3-REM-01 lane's RED is observed locally (`php vendor/bin/phpunit --filter <Lane>`; the mysql lanes on the user-space MySQL :3307) before any push.

## 2. Method (REA → superpowers, per module)

(1) Full recursive read (Catalog 115 / Search 17 files). (2) The trace matrix per surface. (3) Test-matrix re-count on the grep basis `public function test`: Catalog unit 35 / integration 62 / feature 90 = 187; Search 45 / 14 / 14 = 73 (recorded with the basis, per the PM-AUD-02 counting lesson). (4) Concurrency-suite membership: the 14-file mysql suite covers NONE of Catalog's or Search's own lanes (the three grep hits are the money lanes staging the catalog chain) — map it, name the gap. (5) Scheduler registrations in `app/Config/Tasks.php`: none for Catalog/Search — verify the projection is a LIVE read (no indexed copy → no indexing lag surface) and record it. (6) **The cache-namespace discipline** (the §2 row's own next-step): every visibility/write transition names the namespaces it invalidates — a guest must never be served a suspended/archived/unpublished product from cache; a suspended product must leave Search. (7) **The frozen-seam discipline** (the PM2-LIC-04 lesson): every projection Cart/Checkout/issuance consume — `PublishedProductQuery`, `ProductPricingQuery`, `ProductSnapshotAssembler` (the `order_items.license_snapshot` / asset basis) — read for raw-text/array-union decode traps and pinned by a real-DB lane or recorded as the gap. (8) PK/FK posture per migration file.

## 3. Deliverable

`docs/audit/PER-MODULE/PM-AUD-03-CATALOG-SEARCH.md` — the series' third installment: per module (a) the inventory table, (b) the verified-positive lanes with file:line evidence, (c) the findings with severity + remediation checkpoints, (d) the PK/FK posture, (e) the coverage map. Candidate finding classes to VERIFY first-hand (hypotheses from the PM1/PM2 pattern + the rows' next-steps — none is a finding until read):

**Catalog (#2):**
- CAT-A — the product status machine's write shape (PRD §6.3, 12 edges): conditional CAS per transition (`WHERE status = expectedFrom` + verdict) vs guard-then-unconditional-write (the PM1-CHK-01 / PM2-LIC-02 class) across SubmitProductForReview / PickUpProductForReview / DecideProduct / PublishProduct / SuspendProduct / ResolveSuspension / ArchiveProduct — a raced double-decision (approve × reject, publish × suspend) must land exactly one.
- CAT-B — check-then-insert around the UNIQUE anchors (the PM1-ORD-01 / PM2-LIC-03 class): products.slug, family slugs, taxonomy (type, slug), collections.slug, product_versions (product_id, version), product_license_options (product_id, license_template_id), collection_products pair, the tag/category map pairs — is the racing duplicate translated (typed, verify-by-re-read) or a raw UNIQUE death?
- CAT-C — the frozen seams: decode-on-read projections feeding Cart/Checkout/issuance (glyph/language metadata JSON, pricing snapshot, the license basis).
- CAT-D — cache invalidation completeness + the guest stale window on every visibility transition; the public catalog list/detail/specimen queries' cache keys.
- CAT-E — moderation + taxonomy permission floors (MODERATION_PRODUCTS_*, CATALOG_TAXONOMY_MANAGE): denied-before-mutation, IDOR on creator routes (ownership re-verified per use case — CAT-004 sibling rule).
- CAT-F — list endpoints: pagination/filter/sort shapes + the EXPLAIN posture on MySQL against the 020000/163000 indexes (creator_id,status / status,published_at / category_id / tag_id); record queries + indexes; flag any filesort/temp-table path on the storefront lists.

**Search (#3):**
- SRC-A — the published-only predicate is UNCONDITIONAL on every branch (SRC-001): the FULLTEXT branch, the LIKE fallback (family_name/foundry), the suggestion prefix query.
- SRC-B — deterministic order + stable id tiebreak; the pagination shape (offset vs keyset) — SRC-003; relevance sort over an alias.
- SRC-C — currency-aware price filter/sort: never compares mixed currencies; the currency source per row.
- SRC-D — the adapter's MATCH column list ≡ `products_search_ft`'s columns (else MySQL errors or silently degrades relevance); SQLite has no FULLTEXT → the Tests lane runs a different predicate than production (record which lanes prove the MySQL shape — none in the mysql suite = an evidence gap, the PM2-DEL-02 shape).
- SRC-E — edge queries (empty/too-short term, boolean operators, reserved words, unicode) → typed `InvalidSearchTerm`/`InvalidSearchFilter`, never a raw SQL error or a 500.
- SRC-F — search analytics without PII (the `SearchPerformed` payload — SRC-004): the raw term must not persist beyond what the PRD allows.
- SRC-G — engine swappability: the tree ships `SearchAdapterInterface`; the REA map/ADR-0009 name `SearchIndexingPort` — record the naming/shape drift as a documentation finding, not a defect.

## 4. Acceptance criteria

1. Both modules evidence-templated with first-hand file:line evidence; every finding dispositioned with severity and a separate-batch remediation checkpoint.
2. PK/FK posture recorded per migration from the migration files; zero migration paths changed.
3. Master inventory §10.4 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
4. Zero code/schema/workflow paths; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked; DEC-019 (preview policy) and the owner moderation decisions stay OPEN-marked — nothing invented.

## 5. Push plan

Single batch push at completion (per the standing instruction: push when the batch task finishes) → poll the docs-only CI lane + docs-audit-sync → the closure-note commit's own lanes follow the standing next-session recovery pattern. No schema-contract dispatch (migration set unchanged since the Wave B dispatch 52307914192).

## 6. PM-AUD-04 pre-inventory (Engagement + Analytics — captured now, audited next)

| Module | Source | Migrations | Commands | Repos | Routes | Tests (unit/integration/feature, grep basis) | Scheduler |
|---|---|---|---|---|---|---|---|
| Engagement (#4) | 57 | 3 | 10 | 3 | 22 | 51 / 15 / 25 = 91 | — |
| Analytics (#25) | 23 | 1 | 1 | 0 | 3 | 30 / 15 / 8 = 53 | `retention:prune-analytics` daily 04:00 |

Concurrency-suite membership: NONE. Candidate classes: ENG — verified-purchase review creation check-then-insert on its UNIQUE anchor (the PM2-LIC-01 class), the owner-wishlist item upsert (the PM1-CART-01 class), the review moderation/report status transitions (the PM2-LIC-02 class), report-threshold count-then-act; direct-route/IDOR + pagination + moderation permission paths (the §4 row's next-step); scope stays ADR-0026. ANA — PII allowlist/scrub at the recorder boundary (scrub-before-persist, the denied-before-throw discipline), dedup/idempotency of appends, the consent gate, the retention sweep's window + verdict, aggregate consistency (dashboard/funnel) — the §25 row's "dashboard/funnel tests do not prove every required event fires in real journeys".
