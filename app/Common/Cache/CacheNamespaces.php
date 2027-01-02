<?php

declare(strict_types=1);

namespace Common\Cache;

/**
 * Cache-aside namespaces and TTL policy (PRD §15.2, Phase-6).
 *
 * One namespace per cached read seam. The namespace is the invalidation
 * unit: every write use case documents WHICH namespaces it invalidates
 * (see each command's CacheAside::invalidate call, placed after the
 * transaction commits — a rollback must never drop a live entry).
 *
 * TTLs are deliberately per-seam (PRD §15.2: "TTL ditetapkan dari pola
 * perubahan data dan kebutuhan UX, bukan satu nilai global"). A TTL is a
 * staleness CAP only — writes invalidate immediately via the namespace
 * version bump, so the TTL ceiling matters solely when a write path is
 * missed (defense in depth) or under the owner-deployed Redis handler
 * after an unacknowledged hot window.
 *
 * NEVER cached (PRD §15.2 source-of-truth rule, enforced by
 * tests/architecture/NoCacheInSourceOfTruthModulesTest): payment state,
 * order ownership, entitlements, the append-only ledger.
 *
 * Deliberate scope notes (ADR-0018): search results are NOT cached
 * (measured database FULLTEXT search is the §15.3 posture — freshness
 * over reuse); analytics aggregates are NOT cached yet (their write side
 * is the high-frequency wildcard recorder — an invalidation-per-event
 * policy would thrash; deferred with a TTL-only policy when the owner
 * asks for dashboard read relief).
 */
final class CacheNamespaces
{
    /**
     * Category tree / active tags (CAT-003 filters + detail projections).
     * Slow-changing reference data → generous ceiling.
     */
    public const CATALOG_TAXONOMY = 'catalog.taxonomy';

    /**
     * Public catalog listing + product detail projections (CAT-006/007).
     * Writes invalidate immediately; 300 s is the missed-write ceiling.
     */
    public const CATALOG_PRODUCTS = 'catalog.products';

    /**
     * Platform-curated collections index/detail (CAT-009).
     */
    public const CATALOG_COLLECTIONS = 'catalog.collections';

    /**
     * Public creator/store profiles (CRT-002).
     */
    public const CREATOR_STORES = 'creator.stores';

    /**
     * Non-sensitive marketplace settings (PRD §13.2 / §15.2).
     * Financial settings are still cached as raw values — the cache is
     * a read optimization, never a decision authority (commands re-read
     * through the store at execution time — see ADR-0018).
     */
    public const SETTINGS = 'settings';

    /**
     * The marketplace operating-mode ACTIVE configuration (MOM-07, the
     * SSOT §10 "version-aware keys" mapping: the namespace generation IS
     * the config-version pointer — the publisher/executor bump it after
     * commit, the outbox consumer re-bumps on the published event). The
     * 60 s ceiling is the missed-write cap: writes invalidate instantly.
     * A missing configuration is NEVER cached (the fail-closed refusal
     * re-runs every call). Actor authorization decisions are NOT cached
     * (the SSOT's own rule) — the cached seam is the CONFIGURATION; the
     * decisions recompute from it per call.
     */
    public const MARKETPLACE = 'marketplace';

    /**
     * Published blog/CMS pages (D05-BUILD-01, CNT-002): the public
     * /blog list + per-slug detail projections. Article writes
     * (create/update/publish/unpublish) invalidate immediately AFTER
     * commit. The 300 s ceiling bounds TWO staleness shapes: the
     * missed-write cap (same as every seam) AND the scheduled-arrival
     * cap — a future-dated published_at row becomes visible WITHOUT
     * any write at its arrival moment, so only the TTL bounds how long
     * the cached list omits it (the per-slug detail is unaffected: the
     * kernel never caches a null loader result, so absent-slug reads
     * always re-run the deterministic gate).
     */
    public const CONTENT_PAGES = 'content.pages';

    /**
     * Per-namespace TTL ceiling (seconds).
     *
     * @var array<string, int>
     */
    public const TTL = [
        self::CATALOG_TAXONOMY   => 3600,
        self::CATALOG_PRODUCTS   => 300,
        self::CATALOG_COLLECTIONS => 900,
        self::CREATOR_STORES     => 900,
        self::SETTINGS           => 600,
        self::MARKETPLACE         => 60,
        self::CONTENT_PAGES      => 300,
    ];

    /**
     * TTL for a namespace (fallback 300 s for unknown — defensive only;
     * every seam declares its TTL above).
     */
    public static function ttlFor(string $namespace): int
    {
        return self::TTL[$namespace] ?? 300;
    }

    private function __construct()
    {
    }
}
