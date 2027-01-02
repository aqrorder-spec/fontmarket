<?php

declare(strict_types=1);

namespace Modules\Content\Application\Queries;

use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;

/**
 * The admin article listing (D05-BUILD-02; the curation surface's own
 * read over ALL statuses — draft/published/unpublished alike).
 *
 * Deliberately NOT cached (the TaxonomyQuery precedent: the admin
 * listing IS the curation surface and must see fresh rows — only the
 * PUBLIC reads ride CacheAside under content.pages).
 *
 * Read-only; the write surface's authorization lives in the commands
 * (CONTENT_ARTICLES_MANAGE) — the controller gates the page view.
 *
 * @covers CNT-001 (admin read half)
 */
final class AdminArticleQuery
{
    public function __construct(private readonly ArticleRepositoryInterface $articles)
    {
    }

    /**
     * One admin listing page, newest-updated first, bounded.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int}
     */
    public function list(int $page, int $perPage): array
    {
        $rows = array_map(
            static fn ($article): array => [
                'id'           => (int) ($article->id ?? 0),
                'slug'         => $article->slug,
                'title'        => $article->title,
                'status'       => $article->status,
                'published_at' => $article->publishedAt,
                'sanitized_html' => $article->sanitizedHtml,
                'seo_meta'     => $article->seoMeta,
                'author_id'    => $article->authorId,
                'updated_at'   => $article->updatedAt,
            ],
            $this->articles->listForAdmin($page, $perPage),
        );

        return [
            'rows'  => $rows,
            'total' => $this->articles->countForAdmin(),
            'page'  => max(1, $page),
        ];
    }
}
