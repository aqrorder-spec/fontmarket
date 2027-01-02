# D05-BUILD-01 — the Content / Blog MVP root (WO §5; SPEC / PLAN / SDD)

**Trigger (the owner, 2027-01-02, verbatim):** "Lanjut content" — the scope answer the open SCOPE-D05 row was waiting for: **MVP_REQUIRED** (RATIFIED-BY-DIALOG). **DEC-021 (the editorial policy: roles, lifecycle review workflow, SEO ownership, takedown/retention, embed/media allowlist) is NOT part of the answer and stays OPEN** — that is the batch's honest boundary.

**REA (first-hand, this session — the D05 discovery report re-read at the current tree):** zero Content code exists (CNT-001/CNT-002 ABSENT; no `modules/Content`; `app/Views/storefront/pages/` = only 404/maintenance; no content route/permission/table). The SSOT controls are TECHNICAL: **CNT-001** = strict HTML sanitizer anti-XSS + unique slug + deterministic `published_at <= NOW()` publishing; **CNT-002** = cache invalidation on update/unpublish. The kernel seams are all in place (CacheAside remember/invalidate-after-commit, outbox + audit inside AtomicTransaction, RBAC actor, the migrations gate).

## 1. SPEC — what the MVP root IS (the technical controls with fail-closed safe-defaults; nothing policy-shaped invented)

1. **`modules/Content` — the 21st standalone root**: Domain (Article entity, ArticleStatus enum draft|published|unpublished + guarded transitions, SanitizedHtml VO, Slug VO), Application (4 commands + 2 queries), Config (Services + Routes — public read surface), Infrastructure (repository), Presentation (BlogController + storefront views).
2. **`articles` (the discovery §8's first table, bounded):** id BIGINT AI PK · slug VARCHAR(191) UNIQUE · title VARCHAR(191) · sanitized_html MEDIUMTEXT (the sanitizer's OUTPUT — raw input never persists) · status VARCHAR default 'draft' (PHP-enum validated, schema CHECK-free per baseline) · published_at DATETIME NULL · seo_meta JSON NULL (title/description only — sitemap/robots/canonical STAGED: SEO ownership is DEC-021) · author_id INT FK→users RESTRICT (the row's authorship identity — role separation is DEC-021) · created_at/updated_at. **NOT built (staged behind DEC-021):** `article_revisions` (review workflow) and `article_media_refs` (embed/media allowlist).
3. **CNT-001 sanitizer — `Domain\SanitizedHtml` (strict whitelist, no dependency):** allowed elements: p, br, strong, em, u, s, h2, h3, h4, ul, ol, li, blockquote, code, pre, a (href http/https/mailto only + rel="nofollow" forced); EVERYTHING else strips to text content — script/style/iframe/form/object/embed/img/audio/video/svg/math/link/meta/base, all `on*` attributes, class/id/style, javascript:/data: URLs. **img/embeds are NOT allowed at all in the MVP default** (the embed/media allowlist is DEC-021's own question — fail-closed). Sanitize at WRITE (Create/Update); the stored MEDIUMTEXT is the sanitized form.
4. **CNT-001 deterministic publishing gate:** `PublishArticle` sets status published + `published_at` (operator-supplied; NULL = now); the READ side resolves visibility as `status='published' AND published_at <= NOW()` — a future-dated publish is a deterministic scheduled publish (the SSOT gate §12's "scheduled publishing" wording itself); it is NOT the multi-stage review workflow (that is DEC-021, staged).
5. **CNT-002 cache invalidation:** new namespace `content.pages`; the read queries ride `CacheAside::remember`; publish/unpublish/update bump the namespace AFTER commit (the DeleteCollection placement — a rollback never drops a live entry).
6. **Slug CNT-001:** `[a-z0-9-]{1,191}`; UNIQUE collision classified on BOTH CI4 shapes → typed `DuplicateArticleSlug` (the A7 re-read recipe).
7. **Commands (the SuspendProduct recipe):** Create/Update (sanitize + audit `content.article_created/updated`), Publish (`content.article_published` outbox event + audit), Unpublish (event + audit) — all inside AtomicTransaction with outbox + audit rows; RBAC on a NEW `CONTENT_ARTICLES_MANAGE` permission ('content.articles.manage' — ONE manage permission; author/editor/publisher role separation is DEC-021, never invented; admin's wildcard already covers it).
8. **Public surface:** `GET /blog` (published list, newest-first, LIMIT 500 — the A4 bounded-read cap) + `GET /blog/(:slug)` (the deterministic gate; typed 404). Views under `app/Views/storefront/blog/` extending `layouts/public` (the 404 page's own shape); meta description rides the layout's existing var.
9. **Contract v8→v9** (47 files / 81 tables / 70 module tables / +1 FK / +1 unique), MigrationInventoryTest 47, the fixtures pins, **the migrations gate's OWN table manifest** (Lesson 76's third pin surface).

**Out of scope (staged, recorded — never silently dropped):** revisions/review workflow, media refs, embed allowlist beyond none, editorial role separation, SEO surface (sitemap/robots/canonical), takedown/retention policy, scheduled-status as a distinct state — all DEC-021 halves, all OPEN.

## 2. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Phase-1 records (this commit): SCOPE-D05 RATIFIED + register + self-test resync + this plan | packet + register validators green |
| 2 | The module: migration + Domain + Application + repo + Services/Routes + controller/views + permission + namespace constant | lint + RED-first lanes |
| 3 | Lanes: unit (sanitizer allow/deny + stored-XSS bypass fixtures + slug + transitions + publish-gate math), integration (UNIQUE both shapes typed; deterministic visibility incl. future-dated; CNT-002 namespace bump after commit; outbox + audit; RBAC), feature HTTP (list/detail render sanitized; 404; unpublished/future invisible) | full local suite: only the two instrument deltas |
| 4 | Contract v9 regen + the three pins + fixtures + gate manifest | fixtures PASS locally |
| 5 | Commit + push (PAT) | CI + Matrix + Smoke + Sync read step-by-step |
| 6 | Closure: register D05 IMPLEMENTED + root; SCOPE-D05 exits (33 rows); registry row 05; inventory block; Lessons; PROGRESS; memory | validators + §10.2 green at the evidence commit |

## 3. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| One table, not three | `articles` only; revisions + media_refs staged | both remaining tables carry DEC-021 policy (review workflow; embed allowlist) — no dead schema for undecided policy |
| Sanitizer whitelist is a hand-rolled strict whitelist | no new composer dependency | composer is locked; an allowlist-conservative hand sanitizer with stored-XSS fixtures is the fail-closed MVP (the EXPANSIVE allowlist is DEC-021) |
| img/embed NOT allowed at all | the strictest default | the embed/media allowlist is literally DEC-021's question — any choice beyond "none" would be an invented policy |
| ONE manage permission | content.articles.manage | role separation (author/editor/publisher) is DEC-021; admin's '*' wildcard covers manage today |
| Scheduled = a future published_at, not a status | the read-side deterministic gate | the SSOT's own "scheduled publishing" wording; a scheduled STATUS is workflow (DEC-021) |
| Visibility gate in the query, not a cron | `status='published' AND published_at <= NOW()` | deterministic (CNT-001's own word); no scheduler dependency |
| Cache namespace content.pages + invalidate AFTER commit | the DeleteCollection placement | CNT-002 verbatim; a rollback never drops a live entry |
| Contract v9 + the gate manifest | 81 tables | Lesson 76: the gate's EXPECTED_TABLES is the third pin surface |

## 4. Acceptance criteria

- [x] RED observed for the behavioral families before GREEN: the sanitizer's three first-run failures (the orphan-anchor javascript: opener case fixed mid-development; the expectation-typo family — Lesson 82), the created_at NOT NULL insert failure, the assertSee selector-arg trap, and the 68-error MySQL teardown RED on the lane family's first CI run (CI 53293923150) — each root-caused, then green (CI 53295217292).
- [x] Full local suite 2691/11410 with exactly the two recorded instrument deltas + 97 skips (94 env + 2 intl + 1 mysql-race); Security green.
- [x] CNT-001 proven by the stored-XSS fixtures (script/onerror/javascript:/data:/svg/orphan-anchor) + the store-side row equivalence; CNT-002 by the namespace-bump lane (list cached, zero-SQL second read, unpublish recomputes).
- [x] Contract v9 (47/81/70/694/103/70/60) + MigrationInventoryTest 47 + gate manifest + fixtures pins all synced; PK/FK posture: ONE table, ONE FK RESTRICT, ONE unique — no existing PK/FK touched.
- [x] No editorial policy invented (roles/review/retention/embed allowlist stay OPEN with DEC-021); no owner gate closed (7 remaining scope rows + 21 policy rows untouched; DEC-021 stays OPEN in the packet).
- [x] CI 53295217292 + Matrix 53293923197 + Smoke 53293923133 green, read step-by-step; the Sync at the code/rider heads fired the §10.2 tripwire as designed (the closure re-citation handles it — the D06/D17/D13 pattern).

---

## §5. Addendum (2027-01-02) — the rider's ROOT CAUSE: the teardown order became a derived invariant

**Trigger:** the owner's "Fix rider root cause" — the honest reading: rider `3730e85` fixed the one symptom (articles joined the list); the ROOT CAUSE is that the child-first order was REMEMBERED, not derived — a class that had already fired twice (PM-RIDER-03: 53 lanes; D05: 68 lanes) and would fire again on the next table that forgets the list.

**SPEC (the invariant):** for every foreign key in the schema contract whose PARENT is teardown-deleted, the child must be teardown-deleted FIRST. A parent the teardown never deletes (the configuration tables) may keep live children — only PARENT deletes can violate an FK.

**PLAN (landed):** `MysqlConcurrencyTestCase`'s list became the public const `TEARDOWN_TABLES`; `tests/architecture/ConcurrencyTeardownOrderGuardTest.php` derives the invariant from `scripts/database/schema-contract.json`'s `required_foreign_keys` on every run (no database — runs locally and in CI). RED proven by mutation (dropping `fx_rate_snapshots` fails the guard with the exact poisoning-class message).

**The derivation's own findings (back-filled in the same edit):** FIFTEEN latent violations already shipped — ten missing tables (`creator_stores`, `creator_statements`, `user_profiles`, `fx_rate_snapshots` — latent since D06 — `asset_scan_results`, `asset_upload_sessions`, `asset_preview_derivatives`, `product_assets`, `payout_reconciliation_items`, `payout_transactions`) plus one true ORDER break (`order_items` deleted after `asset_versions` despite the FK; moved to sit between `license_snapshots` and `asset_versions`). None had yet exploded only because no MySQL lane had written those rows. The list is now 65 tables, derivation-clean at zero violations.

**SDD:** the guard reads the CONTRACT, not the live database — so it runs under the SQLite/local toolchain too; the SQLite master cleanup (`Table::truncateMaster`) stays outside the guard BY DESIGN (it runs `foreign_keys OFF` — no death possible; its wider row-coverage list remains the soft staleness rule).

**Evidence:** code `6fa1e58`; CI 53304957272 step-by-step (Tests 2692/11435 + 95 env-skips, Security 279/914, MysqlConcurrency 71/2809, CommerceE2E 22/571) — success; local 2692/11416 with exactly the two recorded instrument deltas + 97 skips.
