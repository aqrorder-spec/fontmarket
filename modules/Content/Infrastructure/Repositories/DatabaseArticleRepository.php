<?php

declare(strict_types=1);

namespace Modules\Content\Infrastructure\Repositories;

use Common\Persistence\UniqueKeyViolation;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Domain\Entities\Article;
use Modules\Content\Domain\Exceptions\DuplicateArticleSlug;

/**
 * The articles store over the shared connection (QueryBuilder shapes
 * keep the DBPrefix correct — never raw SQL).
 *
 * insert() classifies the UNIQUE(slug) collision on BOTH CI4 shapes
 * (the CRE-01/A7 recipe): the thrown DatabaseException through
 * UniqueKeyViolation::onTable('articles'), and the silent insert-false
 * arm — each verified by the repository's own re-read (findBySlug)
 * before the typed refusal leaves.
 *
 * listVisible()/findVisibleBySlug() are the ONLY public-read selectors
 * and both carry the deterministic CNT-001 gate
 * (status='published' AND published_at <= $asOf) — a future-dated
 * published row stays invisible until its moment, no cron involved.
 */
final class DatabaseArticleRepository implements ArticleRepositoryInterface
{
    public function insert(Article $article): Article
    {
        $builder = db()->table('articles');

        $inserted = null;

        try {
            $inserted = $builder->insert($this->toRow($article));
        } catch (\Throwable $failure) {
            if (UniqueKeyViolation::onTable($failure, 'articles')) {
                if ($this->findBySlug($article->slug) !== null) {
                    throw DuplicateArticleSlug::forSlug($article->slug);
                }
            }

            throw $failure;
        }

        // The silent shape: CI4 answers false without throwing — the
        // same re-read verification, the same typed refusal.
        if ($inserted === false
            && $this->findBySlug($article->slug) !== null
        ) {
            throw DuplicateArticleSlug::forSlug($article->slug);
        }

        $id = (int) (db()->insertID() ?: 0);

        if ($id > 0) {
            $article->id = $id;
        }

        return $article;
    }

    public function updateContent(int $articleId, string $title, string $sanitizedHtml, ?string $seoMeta, string $updatedAt): bool
    {
        return db()->table('articles')
            ->where('id', $articleId)
            ->update([
                'title'          => $title,
                'sanitized_html' => $sanitizedHtml,
                'seo_meta'       => $seoMeta,
                'updated_at'     => $updatedAt,
            ]) === true;
    }

    public function updateStatus(int $articleId, string $expectedFrom, string $to, ?string $publishedAt, string $updatedAt): bool
    {
        // The CONDITIONAL write — the TransitionGuard discipline moved
        // into the WHERE: the row only moves when it still holds the
        // status the command validated (a concurrent move makes this
        // answer false, never a wrong-state overwrite).
        $row = [
            'status'     => $to,
            'updated_at' => $updatedAt,
        ];

        if ($publishedAt !== null) {
            $row['published_at'] = $publishedAt;
        }

        $moved = db()->table('articles')
            ->where('id', $articleId)
            ->where('status', $expectedFrom)
            ->update($row) === true;

        if ($moved) {
            // MySQL answers update() true even when the WHERE matched
            // zero rows only under CLIENT_FOUND_ROWS; CI4's builder
            // answers the AFFECTED count, but the re-read keeps the
            // contract honest on every engine.
            $check = db()->table('articles')->where('id', $articleId)->get()->getRowArray();

            return $check !== null && (string) $check['status'] === $to;
        }

        return false;
    }

    public function findById(int $articleId): ?Article
    {
        $row = db()->table('articles')
            ->where('id', $articleId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Article::fromRow($row);
    }

    public function findBySlug(string $slug): ?Article
    {
        $row = db()->table('articles')
            ->where('slug', $slug)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Article::fromRow($row);
    }

    public function listVisible(int $limit, string $asOf): array
    {
        $rows = db()->table('articles')
            ->where('status', 'published')
            ->where('published_at <=', $asOf)
            ->orderBy('published_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): Article => Article::fromRow($row),
            $rows,
        );
    }

    public function findVisibleBySlug(string $slug, string $asOf): ?Article
    {
        $row = db()->table('articles')
            ->where('slug', $slug)
            ->where('status', 'published')
            ->where('published_at <=', $asOf)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Article::fromRow($row);
    }

    public function listForAdmin(int $page, int $perPage): array
    {
        // The CouponQuery math (PM5-PRO-04c: the page is bounded and
        // validated — never a hardcoded page 1).
        $page    = max(1, $page);
        $perPage = max(1, $perPage);

        $rows = db()->table('articles')
            ->orderBy('updated_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): Article => Article::fromRow($row),
            $rows,
        );
    }

    public function countForAdmin(): int
    {
        return (int) db()->table('articles')->countAllResults();
    }

    /**
     * @return array<string, mixed>
     */
    private function toRow(Article $article): array
    {
        return [
            'slug'           => $article->slug,
            'title'          => $article->title,
            'sanitized_html' => $article->sanitizedHtml,
            'status'         => $article->status,
            'published_at'   => $article->publishedAt,
            'seo_meta'       => $article->seoMeta,
            'author_id'      => $article->authorId,
            'created_at'     => $article->createdAt,
            'updated_at'     => $article->updatedAt,
        ];
    }
}
