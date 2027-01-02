<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Entities;

/**
 * One article (D05-BUILD-01; CNT-001) — sanitized_html is the
 * sanitizer's OUTPUT (never raw input); the deterministic publish gate
 * lives on the read side (status='published' AND published_at <= NOW()).
 */
final class Article
{
    public ?int $id = null;

    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly string $sanitizedHtml,
        public readonly string $status,
        public readonly ?string $publishedAt,
        public readonly ?string $seoMeta,
        public readonly int $authorId,
        public readonly string $createdAt,
        public readonly string $updatedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['slug'],
            (string) $row['title'],
            (string) $row['sanitized_html'],
            (string) ($row['status'] ?? 'draft'),
            $row['published_at'] === null ? null : (string) $row['published_at'],
            $row['seo_meta'] === null ? null : (string) $row['seo_meta'],
            (int) $row['author_id'],
            (string) $row['created_at'],
            (string) $row['updated_at'],
        );
    }

    /**
     * The deterministic CNT-001 visibility verdict at $asOf.
     */
    public function visibleAt(string $asOf): bool
    {
        return $this->status === 'published'
            && $this->publishedAt !== null
            && $asOf >= $this->publishedAt;
    }

    /**
     * @return array{slug: string, title: string, status: string, published_at: string|null}
     */
    public function toSummary(): array
    {
        return [
            'slug'         => $this->slug,
            'title'        => $this->title,
            'status'       => $this->status,
            'published_at' => $this->publishedAt,
        ];
    }

    /**
     * The cached/rendered public card (list rows — no body: the list
     * projection stays light under its 500-row cap; scalars only, the
     * cache contract).
     *
     * @return array{slug: string, title: string, published_at: string|null}
     */
    public function toCard(): array
    {
        return [
            'slug'         => $this->slug,
            'title'        => $this->title,
            'published_at' => $this->publishedAt,
        ];
    }

    /**
     * The public detail row (scalars only — the cache contract).
     *
     * @return array{slug: string, title: string, sanitized_html: string, published_at: string|null, seo_meta: string|null, author_id: int, created_at: string, updated_at: string}
     */
    public function toView(): array
    {
        return [
            'slug'           => $this->slug,
            'title'          => $this->title,
            'sanitized_html' => $this->sanitizedHtml,
            'published_at'   => $this->publishedAt,
            'seo_meta'       => $this->seoMeta,
            'author_id'      => $this->authorId,
            'created_at'     => $this->createdAt,
            'updated_at'     => $this->updatedAt,
        ];
    }
}
