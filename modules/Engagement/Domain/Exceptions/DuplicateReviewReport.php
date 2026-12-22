<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use DomainException;

/**
 * Duplicate active report (ADR-0026 §6: one report per (review,
 * reporter) — UNIQUE(review_id, reporter_id); re-reporting a review the
 * reporter already reported surfaces as this conflict).
 *
 * @covers ENG-003
 */
final class DuplicateReviewReport extends DomainException
{
    public static function forReporter(int $reporterId, int $reviewId): self
    {
        return new self(sprintf(
            'Reporter #%d already reported review #%d.',
            $reporterId,
            $reviewId,
        ));
    }
}
