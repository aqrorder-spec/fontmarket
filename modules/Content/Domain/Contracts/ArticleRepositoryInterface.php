<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Contracts;

use Modules\Content\Domain\Entities\Article;

/**
 * The articles store (D05-BUILD-01).
 *
 * insert() classifies the UNIQUE(slug) collision on BOTH CI4 shapes
 * into the typed DuplicateArticleSlug (the A7 re-read recipe).
 * updateStatus() is the CONDITIONAL publish/unpublish write (the
 * TransitionGuard discipline in the WHERE).
 */
interface ArticleRepositoryInterface
{
    /**
     * @throws \Modules\Content\Domain\Exceptions\DuplicateArticleSlug
     */
    public function insert(Article $article): Article;

    public function updateContent(int $articleId, string $title, string $sanitizedHtml, ?string $seoMeta, string $updatedAt): bool;

    /**
     * The conditional status move; false when the row holds another status.
     * $updatedAt stamps the row's update moment (the Clock).
     */
    public function updateStatus(int $articleId, string $expectedFrom, string $to, ?string $publishedAt, string $updatedAt): bool;

    public function findById(int $articleId): ?Article;

    public function findBySlug(string $slug): ?Article;

    /**
     * The deterministic visibility gate (CNT-001): status='published'
     * AND published_at <= $asOf — the only public-read selector.
     *
     * @return list<Article>
     */
    public function listVisible(int $limit, string $asOf): array;

    public function findVisibleBySlug(string $slug, string $asOf): ?Article;

    /**
     * The ADMIN listing (D05-BUILD-02): ALL statuses, newest-updated
     * first, bounded per page — the curation surface's own read. NOT
     * cached (the TaxonomyQuery precedent: the admin listing is the
     * surface that must see fresh rows; only the PUBLIC reads ride
     * content.pages).
     *
     * @return list<Article>
     */
    public function listForAdmin(int $page, int $perPage): array;

    /** The admin listing's total row count (the page links' denominator). */
    public function countForAdmin(): int;
}
