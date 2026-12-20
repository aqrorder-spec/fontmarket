# ADR-0018: Cache-aside over the framework cache; file handler MVP, Redis swap at deploy time

- Status: ACCEPTED (2026-12-20 — Phase-6 hardening, PRD §15.2)

## Context

PRD §15.2 (Phase-6 deliverable "Redis cache-aside dengan invalidation") names the initial cache
targets (category tree, stable taxonomy/facets, homepage curated products, public creator/store
profile, public product detail projection, non-sensitive settings) and the rules: namespaced +
versioned keys, a per-write-use-case invalidation strategy, cache never becoming a source of truth
for payment / order ownership / entitlement / ledger, no personal/sensitive data cached, per-seam
TTLs instead of one global value.

The platform already had a measured read path: fixed-budget seams (ERN-1/ERN-4), render-path
runtime counters (ERN-7), and the EXPLAIN evidence lane (`ExplainPlanTest`). Caching is the next
layer over those same seams — it removes the recompute, not the budget discipline.

## Decision

1. **One kernel, no backend coupling**: `Common\Cache\CacheAside` (namespaced + versioned keys,
   per-seam TTL map in `Common\Cache\CacheNamespaces`) over the framework `service('cache')`.
   The application never talks to a handler directly — the same code runs on the file handler
   (MVP baseline, committed `Config\Cache` default) and on the owner-deployed Redis swap
   (`handler = 'redis'` at deploy time; predis/phpredis are already suggest-entries of the locked
   framework set).
2. **Five cached seams** (the PRD's first five targets): taxonomy active filters
   (`catalog.taxonomy`), catalog listing + detail (`catalog.products`), collections index/detail
   (`catalog.collections`), creator store profile (`creator.stores`), typed settings reads
   (`settings`). Entries are ViewModel-safe arrays/scalars — never entities or DTO objects — so
   they stay serialize-portable across handlers.
3. **Invalidation is a write-use-case contract**: every command bumps the namespaces it affects
   AFTER `transCommit()` (a rollback must never drop a live entry). Product lifecycle writes that
   change public visibility bump `catalog.products` AND `catalog.collections` (published counts,
   related-fonts). Commands that change nothing publicly document their NONE strategy in the
   docblock (CreateProduct draft, review transitions, payout profile, application submit).
4. **Never a source of truth**: `tests/architecture/NoCacheInSourceOfTruthModulesTest` scans the
   Payment/Order/Delivery/Finance modules for ANY cache token. Settings values are cached as raw
   values only — the store remains authoritative, and financial commands re-read at execution
   time.
5. **Test-lane posture**: the cache lane is bypassed under the testing environment (fixtures
   stage rows directly, bypassing the invalidation-carrying commands; the render-path budget tests
   re-seed between requests and would read stale entries). Cache behavior is instead proven
   deterministically: `CacheAsideTest` (kernel contract over the framework MockCache) and
   `CacheAsideInvalidationTest` (opt-in enable: DBQuery-statement evidence that the second read
   costs ZERO SQL and the write command forces recomputation).
6. **Deliberately NOT cached**: search results (§15.3 posture — measured FULLTEXT search,
   freshness over reuse; the engine swap seam is the SearchAdapterInterface + the
   `product_published` subscription) and analytics aggregates (the write side is the
   high-frequency wildcard recorder — per-event invalidation would thrash; revisit with a
   TTL-only policy if the owner asks for dashboard read relief).

## Consequences / trade-offs

- Multi-process staleness: under the file handler each fpm/worker process has its own view, so a
  missed invalidation heals per the TTL ceiling (300–3600 s per seam). The Redis swap closes this
  hole (one shared version counter) and is the production posture; the file handler remains the
  committed dev/test default.
- Negative reads are never pinned (a null result is indistinguishable from a miss) — unknown
  slugs/profiles always re-run their bounded query. Accepted: those are the cheap reads.
- The `CacheAside::enable()/disable()` seam is process-global state — tests must restore
  `disable()` in tearDown (mirrored in the two dedicated lanes; all other tests never touch it).
- Rollback: deleting the kernel + the five seam calls + the invalidation lines reverts this ADR;
  no schema, no migration, no data migration involved.

## Evidence

- Suite 998/998 green (4230 assertions) with the five seams wired and the bypass active for the
  non-cache lanes (2026-12-20, session 7).
- `CacheAsideInvalidationTest`: taxonomy / collections / public detail (archived product leaves
  the projection) / creator store / settings — second read = ZERO SQL statements, write command
  forces recomputation with the NEW state.
- `NoCacheInSourceOfTruthModulesTest`: Payment / Order / Delivery / Finance carry zero cache
  references.
