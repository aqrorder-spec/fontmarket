<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Article unpublished event (D05-BUILD-01; CNT-002's invalidation
 * trigger rides the same boundary) — the pair of ArticlePublished.
 */
final class ArticleUnpublished extends DomainEvent
{
    public function __construct(
        private readonly int $articleId,
        private readonly string $slug,
        private readonly int $unpublishedBy,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'content.article_unpublished';
    }

    public function aggregateId(): int|string
    {
        return $this->articleId;
    }

    /**
     * @return array{article_id: int, slug: string, unpublished_by: int}
     */
    public function payload(): array
    {
        return [
            'article_id'    => $this->articleId,
            'slug'          => $this->slug,
            'unpublished_by' => $this->unpublishedBy,
        ];
    }
}
