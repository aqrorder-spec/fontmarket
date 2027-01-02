<?php

declare(strict_types=1);

namespace Modules\Content\Domain\Exceptions;

use RuntimeException;

/**
 * Article validation/lifecycle refusal — the command's own typed
 * failure, never a framework 500.
 */
final class InvalidArticleState extends RuntimeException
{
    public static function fromTransitionFailure(\Common\State\InvalidTransitionException $exception): self
    {
        return new self($exception->getMessage(), 0, $exception);
    }

    public static function forSlug(string $slug): self
    {
        return new self(sprintf(
            'The slug %s is invalid: lowercase letters, digits and single hyphens, 1..191 characters.',
            $slug === '' ? '(empty)' : '"' . $slug . '"',
        ));
    }

    public static function forTitle(string $reason): self
    {
        return new self('The article title is invalid: ' . $reason);
    }

    public static function forTransition(string $from, string $to): self
    {
        return new self(sprintf(
            'The article transition %s -> %s is not allowed (draft -> published, published -> unpublished, unpublished -> published).',
            $from,
            $to,
        ));
    }
}
