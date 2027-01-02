<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Exceptions;

use RuntimeException;

/**
 * The UNIQUE(slug) collision (CNT-001) — classified on BOTH CI4 shapes
 * (the thrown DatabaseException through UniqueKeyViolation and the
 * silent insert-false arm, each verified by the repository's own
 * re-read — the A7 recipe).
 */
final class DuplicateArticleSlug extends RuntimeException
{
    public static function forSlug(string $slug): self
    {
        return new self(sprintf('An article already exists with the slug "%s".', $slug));
    }
}
