<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use DomainException;

/**
 * Duplicate-review conflict (ADR-0026 §4: one review per (buyer,
 * product), enforced by UNIQUE(buyer_id, product_id) — the pre-insert
 * lookup is advisory; the constraint race surfaces as this conflict,
 * translated to a safe buyer message by the presentation layer).
 *
 * @covers ENG-001
 */
final class DuplicateReview extends DomainException
{
    public static function forBuyerProduct(int $buyerId, int $productId): self
    {
        return new self(sprintf(
            'Buyer #%d already reviewed product #%d.',
            $buyerId,
            $productId,
        ));
    }
}
