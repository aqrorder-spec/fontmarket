# D05-BUILD-02 — the Content / Blog admin write surface (the D05-BUILD-01 plan §1's own staged follow-up; SPEC / PLAN / SDD)

**Trigger (the owner, 2027-01-02):** the "Lanjut?" dialog's chosen continuation — the ONE agent-side item the D05-BUILD-01 plan §1 recorded as staged: "the admin HTTP surface rides a later batch (the command API + CONTENT_ARTICLES_MANAGE exist)". Zero new gates: the four commands and the permission are already shipped and tested; this batch is PRESENTATION + an admin read seam only. **DEC-021 (the editorial policy) stays exactly as OPEN as before** — the surface is one manage-permission CRUD, never a role workflow; revisions/review/SEO/embed stay staged.

**REA (first-hand, this session):** the precedent shape is `AdminCouponsController` + `CouponsAdminTest` + `app/Views/admin/promotions/coupons.php` (a module-local admin surface over existing commands): session-filter route group; `currentActor()` null → login; the permission gate runs BEFORE the form is read (the PM5-PRO-04d discipline); typed command refusals → `backWithError()` flash; `PageRequest`-bounded listing (PM5-PRO-04c: hardcoded page 1 was a recorded defect); the admin listing is deliberately NOT cached (the TaxonomyQuery precedent — the curation surface must see fresh rows); forms carry `csrf_field()`; the admin nav carries the surface's link. The Content seams all exist: `CreateArticle`/`UpdateArticle`/`PublishArticle`/`UnpublishArticle` (AtomicTransaction + audit + outbox + CNT-002 invalidation) and `CONTENT_ARTICLES_MANAGE` (admin's `*` covers it).

## 1. SPEC

1. **`AdminArticleQuery`** (Application/Queries, NOT cached): `list($page, $perPage)` over a NEW repository method `listForAdmin($page, $perPage)` — ALL statuses, `ORDER BY updated_at DESC, id DESC`, LIMIT/OFFSET (the CouponQuery math: `max(1,$page)`, offset `($page-1)*$perPage`), plus `countForAdmin()` for the page links. Admin rows are fresh by design.
2. **`AdminArticlesController`** (modules/Content/Presentation; the coupon shape verbatim):
   - `GET /admin/content/articles` — the list + create form + per-row edit/publish/unpublish;
   - `POST /admin/content/articles` — store (slug, title, body_html, seo_meta);
   - `POST /admin/content/articles/{id}` — update (title, body_html, seo_meta — slug immutable);
   - `POST /admin/content/articles/{id}/publish` — publish with an OPTIONAL `published_at` (empty = now; the datetime-local form value normalized to `Y-m-d H:i:s`);
   - `POST /admin/content/articles/{id}/unpublish`.
   Every action: `currentActor()` → login; `requirePermission(CONTENT_ARTICLES_MANAGE)` BEFORE reading the form; typed refusals (`InvalidArticleState`, `DuplicateArticleSlug`, `ArticleNotFound`) → flash error, never a 500; success → flash message.
3. **Routes**: `group('admin/content', ['filter' => 'session', 'namespace' => 'Modules\Content\Presentation'])` in `modules/Content/Config/Routes.php` (the aggregator already requires the file).
4. **Views**: `app/Views/admin/content/articles.php` — the coupons-view shape (flash message/error, create form, per-row `<details>` edit form, status badges draft/published/unpublished with published_at, publish form with the optional scheduled field, unpublish form; pagination via `?page=`); `layouts/admin` nav gains the Content link.
5. **Zero schema** — the contract v9 does not move; no migration; no gate manifest change. PK/FK posture: untouched.

## 2. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Repository `listForAdmin`/`countForAdmin` (interface + DB repo) + `AdminArticleQuery` + Services wiring | lint + integration lane green |
| 2 | Controller + routes + views + nav link | lint |
| 3 | Feature HTTP lanes (the CouponsAdminTest shape): guest → login; buyer → bounced; admin sees list+form; create round-trip stores SANITIZED + audit; update re-sanitizes; publish lands status+published_at+outbox+audit; unpublish; double-publish answers the typed flash, not a 500; scheduled publish via the form field | RED observed per family, then green |
| 4 | Full local suite (the two recorded instrument deltas + skips) + push (PAT) | CI + Smoke + Sync read step-by-step |
| 5 | Closure: plan ticked; register evidence re-cite if CI runs at a new code head; PROGRESS/SDD; memory | validators + §10.2 green at the evidence commit |

## 3. SDD ledger

| Decision | Value | Why |
|---|---|---|
| One manage permission, one flat CRUD | no role workflow | DEC-021 stays OPEN — author/editor/publisher separation is its question; admin's `*` covers the surface today |
| Admin listing NOT cached | TaxonomyQuery precedent | the curation surface must see fresh rows; only the PUBLIC reads ride content.pages |
| PageRequest-bounded list, 20/page | the coupon shape | PM5-PRO-04c: hardcoded page 1 was a recorded defect |
| `published_at` optional form field, normalized | operator-supplied = the command's own contract | the deterministic gate is already the read side; scheduling is the SSOT's own wording |
| Typed refusals as flash errors | the coupon shape | never a framework 500 on a valid-but-refused admin action |

## 4. Acceptance criteria

- [x] RED observed before GREEN: the datetime-local scheduling find (the moment silently fell to publish-now — fixed in-lane, a new lane pins the refusal) plus the full family then green (11/45).
- [x] Full local suite 2703/11473 with exactly the two recorded instrument deltas + 97 skips; Security 279/914 green.
- [x] The stored body is the sanitizer's output on BOTH write paths — proven by the HTTP round-trip rows (the script/anchor attack fixtures).
- [x] Zero schema: contract v9 + gate manifest + MigrationInventoryTest untouched (Matrix 53308023818 verifies the contract on both engines).
- [x] No editorial policy invented (DEC-021 stays OPEN); no owner gate closed.
- [x] CI + Smoke green at the pushed heads (53308023887 @7afbb7d, 53308055805 @bb0caf0, Smoke live 53308023817 — read step-by-step); the Sync fires the §10.2 tripwire at the code heads as designed and the closure re-citation satisfies it.
