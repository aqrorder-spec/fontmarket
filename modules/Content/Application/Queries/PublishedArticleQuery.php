<?php

declare(strict_types=1);

namespace Modules\Content\Application\Queries;

use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Time\Clock;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;

/**
 * The public read side (CNT-001's deterministic gate + CNT-002's cache).
 *
 * Both reads resolve visibility as status='published' AND
 * published_at <= NOW() — the repository carries the gate; a
 * future-dated published row stays invisible until its moment, with
 * no cron involved (the query is simply re-run).
 *
 * Cache-aside (CNT-002): the LIST rides remember() under
 * content.pages; every write use case bumps the namespace AFTER
 * commit. The per-slug DETAIL is deliberately uncached-by-miss: the
 * kernel never caches a null loader result, so an absent slug always
 * re-runs the bounded deterministic gate — visibility flips are exact,
 * and the TTL ceiling only bounds how long a cached list omits a
 * newly-arrived scheduled row.
 *
 * Read-only; no authorization gate — the public surface (guests
 * included; blog reads are the storefront's own posture).
 *
 * @covers CNT-001 CNT-002
 */
final class PublishedArticleQuery
{
    private const LIST_LIMIT = 500;

    public function __construct(
        private readonly ArticleRepositoryInterface $articles,
        private readonly Clock $clock,
    ) {
    }

    /**
     * The /blog listing, newest-first, bounded (the A4 bounded-read
     * cap: LIMIT 500 — the same cap the public catalog carries).
     *
     * @return list<array<string, mixed>> ViewModel rows (never entities —
     *                                       the cache contract)
     */
    public function listPublished(): array
    {
        return CacheAside::remember(
            CacheNamespaces::CONTENT_PAGES,
            'blog.list',
            fn (): array => array_map(
                static fn ($article): array => $article->toCard(),
                $this->articles->listVisible(self::LIST_LIMIT, $this->clock->nowString()),
            ),
        );
    }

    /**
     * The /blog/(:slug) detail — the deterministic gate; null when the
     * slug is unknown, not yet published, or published_at still in the
     * future (never cached when null — the kernel contract).
     *
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        $article = $this->articles->findVisibleBySlug($slug, $this->clock->nowString());

        return $article === null ? null : $article->toView();
    }
}
