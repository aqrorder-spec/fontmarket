<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use DomainException;

/**
 * Verified-purchase eligibility refusal (PRD §6.11: "Buyer hanya dapat
 * memberikan review sesuai purchase/eligibility policy yang disahkan";
 * ADR-0026 §2). Distinct from DuplicateReview: an ineligible buyer never
 * reaches the duplicate check.
 *
 * @covers ENG-001
 */
final class ReviewNotEligible extends DomainException
{
    public static function noActiveEntitlement(int $buyerId, int $productId): self
    {
        return new self(sprintf(
            'Buyer #%d has no active entitlement for product #%d, so no review can be submitted.',
            $buyerId,
            $productId,
        ));
    }
}
