<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Contracts;

/**
 * Checkout-side LIVE product identity projection (CHK-001/CHK-002; PRD
 * §8.3 documented seam gap, Cart module precedent — see the implementing
 * CheckoutProductProjection for the reconciliation note).
 *
 * Why this contract exists: the frozen Catalog read seams are slug-keyed
 * (PublishedProductQueryInterface::findPublishedBySlug) or option-scoped
 * (ProductPricingQueryInterface), while checkout_sessions snapshots carry
 * the STABLE product id — and confirm-time live revalidation needs the
 * product's current row facts (display name, published status, base
 * price, currency, creator identity) resolvable FROM that id, exactly the
 * gap Modules\Cart\Infrastructure\Repositories\CartProductProjection
 * documented and solved for the cart read path.
 *
 * Implementations: Modules\Checkout\Infrastructure\Repositories\
 * CheckoutProductProjection; tests bind a stub.
 *
 * @covers CHK-001 CHK-002
 */
interface CheckoutProductProjectionInterface
{
    /**
     * Live identity rows for the given product ids (one bounded read).
     * Unknown ids are absent from the map; the row shape is
     * ['slug' => string, 'display_name' => string, 'status' => string,
     *  'price_amount_minor' => ?int, 'currency' => ?string,
     *  'creator_id' => int, 'creator_display_name' => string].
     *
     * @param list<int> $productIds
     *
     * @return array<int, array<string, mixed>> product id => identity row
     */
    public function identityMap(array $productIds): array;
}
