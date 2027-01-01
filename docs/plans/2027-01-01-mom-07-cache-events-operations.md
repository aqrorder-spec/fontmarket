# MOM-07 — cache/events/operations (SPEC / PLAN / SDD)

**Source:** the continuing MOM series ("lanjut" after MOM-05/06 closed at `2727f6f`). The owner SSOT §13 MOM-07: "Test version propagation, drift metrics, duplicate/out-of-order events, stale cache, and recovery" over §10 (cache, events, propagation). Acceptance rows answered: **A-12** (duplicate config event → idempotent) and **A-13** (stale instance config → refresh or fail closed for critical action). MOM-08 (full dual-mode regression + performance) remains the final batch.

**Entry state (first-hand):** `main` HEAD `2727f6f` (CI 53143895754 + sync 53143922793 success). The repo already owns the §10 machinery: `CacheAside` (namespaced + version-embedded keys — a namespace bump IS the invalidation; the SSOT's "version-aware keys" map onto the repo's own generation scheme), the transactional outbox with the OutboxProcessor replay, and the five MOM events (Published + Transition Requested/Approved + ModeChanged). The resolver/provider/navigation re-read the active configuration on EVERY call today — the hot-read seam MOM-07 caches.

## 0. SPEC (from the SSOT's own mandates)

1. **Version-aware caching (§10 performance note):** a `CachedMarketplaceConfigurationRepository` decorator caches the ACTIVE configuration (row + overrides arrays — ViewModel-safe, never entities) under the NEW `CacheNamespaces::MARKETPLACE` namespace (TTL 60s ceiling). Applied ONLY to the hot read bindings — `capabilityResolver`, `operatingModeProvider` (and through them the navigation projection): ONE config read per cache generation, `decideMany` stays one batched pass. **Critical/admin paths (publisher, transitions, executor) keep the UNCACHED repository — fresh reads, fail-closed CAS** (A-13's "fail closed for critical action"). A null result (no active configuration) is NEVER cached — the fail-closed refusal re-runs every call. Cache disabled under the testing environment by default (the suite's standing posture) — zero behavior change for every existing lane.
2. **Write-path invalidation (the repo's own contract):** publisher + executor bump `CacheAside::invalidate(MARKETPLACE)` AFTER the atomic commit — a rollback never drops a live entry; the bump orphans every generation's keys instantly (the §10 "cache by config/registry version" semantics: the namespace generation IS the config version pointer).
3. **Consumer (§10 events):** `InvalidateMarketplaceCache` subscribes `settings.marketplace_operating_mode_changed` + `settings.marketplace_configuration_published` on the kernel EventDispatcher (the Notification module's explicit per-event-name pattern — Settings now subscribes its OWN events; the module docblock's "no event subscriptions" note updates accordingly). **Idempotent (A-12):** a duplicate event re-bumps harmlessly — no exception, no duplicate effects. **Stale/out-of-order (A-13 consumer half):** the payload's version is compared against the LIVE version (authoritative DB read, uncached): a stale event (payload < live) logs and no-ops; equal/greater invalidates. Out-of-order pairs converge on the live state.
4. **Drift/observability (§10 "measure", agent-side scope):** unknown-capability lookups log a warning (the resolver's UNKNOWN branch — the "unknown capability lookups" metric); version transitions are already observable through the outbox events + audit rows; the honest boundary: dashboards/alerting on those metrics are owner infra — recorded as a production gap, never claimed.

### Non-goals (recorded, not silently dropped)

- MOM-08 (full dual-mode regression, both engines, performance lanes) — its own batch.
- Redis cross-instance propagation (ADR-0018 owner posture — the file handler is the MVP baseline; the namespace bump invalidates the local instance; cross-instance invalidation rides the owner's cache backend swap + the outbox consumer).
- Metrics dashboards/alerting (owner infra).
- No HTTP/admin surface (the standing D28-recorded gap).

## 1. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | `CacheNamespaces::MARKETPLACE` (+ TTL 60) + `CachedMarketplaceConfigurationRepository` + the hot-binding swaps in Settings Services | unit lanes (load-once, invalidate, null-never-cached) |
| 2 | Publisher + executor post-commit invalidation | integration lanes |
| 3 | `InvalidateMarketplaceCache` subscriber + Settings Services registration (docblock update) | A-12 duplicate / A-13 stale / out-of-order lanes |
| 4 | The unknown-lookup warning in the resolver | the existing integration lane asserts the log |
| 5 | Full local suite (two calibrated deltas only) + push + CI/Smoke/Docs-sync first-hand | every step green |
| 6 | Docs: inventory §22, SDD ledger ADR-0041 + change log, register D28 note, PROGRESS, MEMORY lesson; agent memory | validators green |

## 2. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Cache the CONFIGURATION (not decisions) | arrays under one namespace | the SSOT's "never cache actor authorization decisions" — decisions recompute from the cached config per call |
| Decorator over the REPOSITORY (not the resolver) | one seam, three consumers (resolver/provider/navigation) | the SSOT's batch-resolution note holds; the publisher/transitions stay uncached by binding |
| TTL 60 | the "staleness CAP" contract | writes invalidate instantly via the bump; the ceiling covers missed-write defense |
| Null never cached | `CacheAside::get()` cannot distinguish stored null | the configMissing fail-closed refusal re-runs every call |
| Stale event = log + no-op | the live DB is authoritative | the newer event (or write-path bump) already invalidated |
| Zero migrations | pure application layer | PK/FK posture unchanged |

## 3. Acceptance criteria

- [ ] Unit lanes: the decorator loads once per generation, serves the second read from the cache, reloads after invalidation, and NEVER caches a null.
- [ ] Integration lanes (CacheAside enabled, DBQuery-counted, the CacheAsideInvalidationTest pattern): second resolver read = ZERO SQL; publisher v2 → the resolver sees v2 immediately (the write-path bump); the transition executor's completion → the resolver sees the new mode; A-12 duplicate dispatch idempotent; A-13 stale event no-ops; out-of-order pair converges.
- [ ] Full local suite green (only the two calibrated toolchain deltas — cache disabled under testing by default, zero behavior change).
- [ ] CI + Smoke + Docs Audit Sync green at the batch head, read first-hand.
- [ ] Zero migrations; the packet's 36 rows untouched.
