<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Exceptions;

use RuntimeException;

/**
 * The typed public-read refusal: unknown slug, or the deterministic
 * CNT-001 visibility gate refused it (not published / published_at in
 * the future).
 */
final class ArticleNotFound extends RuntimeException
{
    public static function forSlug(string $slug): self
    {
        return new self(sprintf('No published article exists with the slug "%s".', $slug));
    }

    public static function forId(int $articleId): self
    {
        return new self(sprintf('No article exists with the id %d.', $articleId));
    }
}
