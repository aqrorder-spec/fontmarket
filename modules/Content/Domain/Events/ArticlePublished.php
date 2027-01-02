<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Article published event (D05-BUILD-01; CNT-001) — appended inside the
 * SAME AtomicTransaction as the status move (invariant 15). The
 * deterministic visibility gate stays on the READ side; this event
 * states the publication fact (status moved to published at the given
 * published_at).
 */
final class ArticlePublished extends DomainEvent
{
    public function __construct(
        private readonly int $articleId,
        private readonly string $slug,
        private readonly ?string $publishedAt,
        private readonly int $publishedBy,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'content.article_published';
    }

    public function aggregateId(): int|string
    {
        return $this->articleId;
    }

    /**
     * @return array{article_id: int, slug: string, published_at: string|null, published_by: int}
     */
    public function payload(): array
    {
        return [
            'article_id'   => $this->articleId,
            'slug'         => $this->slug,
            'published_at' => $this->publishedAt,
            'published_by' => $this->publishedBy,
        ];
    }
}
