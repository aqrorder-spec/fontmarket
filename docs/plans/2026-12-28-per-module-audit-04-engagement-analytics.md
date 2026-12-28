# Batch Plan — PM-AUD-04: Per-Module Deep Audit — Engagement + Analytics (the post-purchase pair; the series' rows 4/25)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** prepared on the user's "sambil menunggu ci prepare task selanjutnya yang masih open sesuai workflow (REA -> superpowers)" while PM3-REM-01's GREEN runs — the recorded sequencing's installment after PM3-REM-01 (PM-AUD-03 §4; pre-inventoried in the PM3 plan §6); executed on the next "lanjut" once PM3-REM-01 closes.
**Baseline:** the PM3-REM-01 closure commit (the Engagement/Analytics trees are untouched by every batch since the Wave D baseline — to be proven by diff at execution).
**Scope:** the second half of the recorded group "rows 2/3/4/25" — Engagement (57 files: 10 commands, 3 repositories + 4 models, 3 queries, 3 contracts, 4 entities, 3 enums, 8 typed exceptions, 2 policies, 3 migrations, 22 route registrations) + Analytics (23 files: 1 command, 2 recorders, 2 queries, 3 read/repository contracts, 1 migration, 2 admin routes). Tests on the grep basis `public function test`: Engagement unit 51 / integration 15 / feature 25 = 91; Analytics 30 / 15 / 8 = 53. The mysql-concurrency suite (now 17 files) covers NONE of the pair.

## 1. Batch nature

- **READ-ONLY deep audit** of both module roots: every route → validation → command → policy → repository SQL → migration → test mapping read first-hand. Findings become remediation work items (PM4-REM-01 if warranted), never in-batch edits.
- **Docs-only paths:** `docs/**` (this plan, one deliverable under `docs/audit/PER-MODULE/`, the master inventory §10.6 append, PROGRESS/SDD_LEDGER/MEMORY rows).
- **The real-engine rule (PM-AUD-03's lesson, now standing):** any platform-divergent SQL in the pair — the analytics aggregate/funnel date functions, the prune sweep's window — is EXECUTED against the local user-space MySQL during the audit (read-only probes), never only read.
- **PK/FK audit (first-hand from the migration files, keys precede their tables):** `reviews` PK + UNIQUE(buyer_id, product_id) + KEY(product_id, status) + KEY(status, id) + FK product_id / buyer_id / moderated_by → RESTRICT · `wishlists` PK + KEY(owner_id, id) + FK owner_id RESTRICT · `wishlist_items` PK + UNIQUE(wishlist_id, product_id) + 2 FKs RESTRICT · `review_reports` PK + UNIQUE(review_id, reporter_id) + KEY(status, id) + KEY(review_id) + FK review_id / reporter_id / moderated_by RESTRICT (Engagement migrations 100000 / 100100 / 100200) · `analytics_events` PK + KEY(event_name, occurred_at) + KEY(occurred_at) + KEY(actor_id), **no UNIQUE, no FK** (append-only, soft actor reference — Analytics migration 130000). Zero migration paths changed.

## 2. Method (REA → superpowers, per module)

(1) Full recursive read (Engagement 57 / Analytics 23). (2) The trace matrix per surface (Engagement's 22 routes across five groups: public product reviews; `session` review update/delete/report — the report route carries `ratelimit`; public wishlist view; `session` wishlist mutations; `account/wishlists`; `admin` review moderation — permission floors named per command). (3) Test-matrix re-count on the grep basis. (4) Concurrency-suite membership mapped. (5) Scheduler: `retention:prune-analytics` daily 04:00 (`app/Config/Tasks.php`) — the sweep's window, verdict and affected rows. (6) **The frozen-seam discipline:** Engagement consumes Catalog (`PublishedProductQuery` cards for wishlistability/review subjects — `ProductNotWishListable`) and **License** (`ReviewEligibilityQuery` — the verified-purchase gate: which entitlement states count, DEC-012/013 posture) — read for contract/decode drift (the PM2-LIC-04 class); Analytics consumes EVERY module through the outbox wildcard (`DomainEventRecorder`) — read the payload union (`$payload + [...]`, left keys win) and the key-based scrub regex (`/email|password|token|secret|url/i`) for nested payloads and value-level leakage. (7) **The taxonomy coverage map (the §25 row's own next-step):** each of the REA §6 minimum events (`catalog.product_viewed`, `catalog.search_performed`, `catalog.specimen_interacted`, `cart.item_added`, `checkout.started`, `payment.succeeded`, `payment.failed`, `order.fulfilled`, `delivery.download_requested/succeeded/failed`, `creator.product_submitted`, `moderation.product_approved/rejected`) → its emitter (file:line) → its test → "dashboard/funnel tests do not prove every required event fires in real journeys". (8) PK/FK posture per migration.

## 3. Deliverable

`docs/audit/PER-MODULE/PM-AUD-04-ENGAGEMENT-ANALYTICS.md` — the series' fourth installment: per module (a) inventory, (b) verified-positive lanes with file:line evidence, (c) findings with severity + remediation checkpoints, (d) PK/FK posture, (e) coverage map. Candidate finding classes to VERIFY first-hand (hypotheses — none a finding until read):

**Engagement (#4, scope = ADR-0026):**
- ENG-A — `SubmitReview`: the verified-purchase gate (`ReviewNotEligible` through `LicenseReviewEligibilityQuery`) and the check-then-insert on `reviews UNIQUE(buyer_id, product_id)` (the typed `DuplicateReview` pre-check; the racing duplicate's shape — the PM3-CAT-02 class).
- ENG-B — `AddWishlistItem` on `wishlist_items UNIQUE(wishlist_id, product_id)` (typed `DuplicateWishlistItem`; upsert vs raw race — the PM1-CART-01 class) + wishlistability through the Catalog card seam.
- ENG-C — moderation transitions (`ModerateReview`, `ModerateReviewReport`; the `where('status', …)` reads at `DatabaseReviewRepository` :118/:128 and `DatabaseReviewReportRepository` :96 — conditional CAS or guard-then-unconditional? the `ReviewStatus`/`ReviewReportStatus` MAPs drift-locked?); the rating summary's consistency under moderation (approved-only aggregation).
- ENG-D — ownership/IDOR on every mutation (`UpdateOwnReview`, `DeleteOwnReview`, `RemoveWishlistItem`, `UpdateWishlistVisibility`; `WishlistAccessDenied`); public wishlist visibility (`WishlistVisibilityPolicy`: private → 404-identical?); report thresholds count-then-act (does an auto-hide rule exist?).
- ENG-E — list pagination/sort determinism (reviews by product; admin queues); scope alignment (no social follow/feed without a new decision).

**Analytics (#25):**
- ANA-A — the taxonomy coverage map (above) — the evidence-gap class (PM3-COV-01's shape).
- ANA-B — PII posture: key-based scrub only (values uninspected; nested arrays?), the consent integration (PRD §? — is there a consent gate at all?), retention (365 days; the prune sweep), the PM3-SRC-03 term_hash note carried.
- ANA-C — dedup/idempotency: `analytics_events` has no UNIQUE event id — the outbox's at-least-once redelivery → duplicate events → double-counted aggregates? (the OUT-001 claim-with-lease protects event-vs-event; what about a replayed domain event?)
- ANA-D — aggregate/funnel SQL: window boundaries, timezone (UTC vs app), division by zero, actor scoping; the two admin routes' permission floors (sensitive aggregates — session + which permission?); EXECUTE the queries on the local MySQL (date-function divergence).
- ANA-E — the recorder's payload union (`$payload + [...]` — left keys win: a domain event carrying the recorder's own keys silently drops the recorder's values — the PM2-LIC-04 class verbatim) and the `DomainEventRecorder` wildcard subscription's failure posture (never break the dispatching module).

## 4. Acceptance criteria

1. Both modules evidence-templated with first-hand file:line evidence; every finding dispositioned with severity and a separate-batch remediation checkpoint; the taxonomy coverage map complete (14 events → emitter → test).
2. PK/FK posture recorded per migration from the migration files; zero migration paths changed.
3. Master inventory §10.6 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
4. Zero code/schema/workflow paths; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked; ADR-0026 scope and the DEC register untouched — nothing invented.

## 5. Push plan

Single batch push at completion → poll the docs-only CI lane + docs-audit-sync → the closure-note commit's own lanes follow the standing next-session recovery pattern. No schema-contract dispatch. After PM-AUD-04 the recorded sequencing continues: rows 1/7/11/23/27 (Identity, Creator, Notification, Admin, Settings) → 15/16 LAST (Payment/Finance, riding their FIN-CP02 trails).

## 6. Push record (append-only) + deviations from §1-§4, recorded honestly

| Push | Content | CI |
|---|---|---|
| Audit | the deliverable + master inventory §10.6 + PROGRESS/SDD_LEDGER/MEMORY rows + this record | docs-only lane + Docs Audit Sync — ids recorded in the deliverable's §6 closure record |

Deviations and corrections, first-hand: the scope line's "22 route registrations" for Engagement is **16 registrations in 6 groups** (`Config/Routes.php` :51-:84); Analytics is 24 files (23 PHP + README), not 23. The hypothesis ANA-E ("the recorder's `$payload + […]` union … the PM2-LIC-04 class verbatim") was REJECTED on the read — the union is by design and no emitter carries the reserved `_` meta keys. The ENG-D "auto-hide rule" question: none exists (a report never auto-suspends — verified in `ModerateReviewReport`). Beyond the plan's hypotheses the audit found PM4-ENG-03 (the single-page queues) and PM4-ANA-02/03/05, and it added an instrument the plan did not name — the MUTATION PROBE (the wildcard sink was unwired locally and the full Tests suite stayed GREEN (2186 tests / 9813 assertions / 50 skipped — identical to the baseline), i.e. deleting the only path of 10 of the 14 minimum events changes not one assertion;). §2's step (6) "the real-engine rule" was executed twice (the aggregate SQL on MySQL; the at-least-once replay — the latter PROVED PM4-ANA-01). Acceptance criteria 1-4 met: both modules evidence-templated, the 14-event map complete, PK/FK recorded from the migration files, zero code/schema/workflow paths, HARN frozen, no credentials, the DEC register untouched (three owner notes recorded OPEN, none decided).
