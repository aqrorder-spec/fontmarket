<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use DomainException;

/**
 * Illegal review state usage (ADR-0026 §5): editing a review outside its
 * owner-edit window (only pending is editable), or an illegal moderation
 * transition (TransitionGuard violations are surfaced with context).
 *
 * @covers ENG-001 ENG-002
 */
final class InvalidReviewStatus extends DomainException
{
    public static function notEditable(string $status): self
    {
        return new self(sprintf('A %s review cannot be edited by its owner.', $status));
    }

    public static function transition(string $from, string $to): self
    {
        return new self(sprintf('Illegal review moderation transition %s -> %s.', $from, $to));
    }

    /**
     * PM4-ENG-01 (PM-AUD-04): the conditional write was refused — the row
     * (or, for a decision, the content under it) changed since it was read
     * as $staleStatus. Nothing was written; the caller reloads and retries.
     */
    public static function concurrentlyModified(int $reviewId, string $staleStatus): self
    {
        return new self(sprintf(
            'Review #%d changed since it was read as %s. Reload it and try again.',
            $reviewId,
            $staleStatus,
        ));
    }
}
