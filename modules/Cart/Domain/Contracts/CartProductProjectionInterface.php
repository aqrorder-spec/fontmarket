<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Contracts;

/**
 * Read seam for the product-identity fields a cart view needs per item
 * (slug, display name, current published status, base price) — keyed by
 * product id (cart_items stores the stable id, never the mutable slug).
 *
 * ⚠ CROSS-MODULE PROJECTION READ — sanctioned MVP projection, mirroring the
 * Search module's PublishedProductProjection precedent: the frozen Catalog
 * read seams are slug-keyed (PublishedProductQueryInterface) or
 * option-scoped (ProductPricingQueryInterface), and neither resolves a
 * product's identity fields FROM an id, which the cart read path needs.
 * This port keeps that gap behind ONE swappable interface; the Cart module
 * never writes to Catalog-owned tables (PRD §8.3) and ALL Catalog
 * table/column assumptions live in the single implementation
 * (Modules\Cart\Infrastructure\Repositories\CartProductProjection) as the
 * reconciliation point. When Catalog exposes an id-based public product
 * query, swap the implementation — the application layer does not change.
 *
 * @covers CHK-001 CHK-002
 */
interface CartProductProjectionInterface
{
    /**
     * Identity rows for the requested product ids (absent ids simply do not
     * appear — the caller treats them as no-longer-purchasable). Explicit
     * projection, never SELECT *.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array{slug: string, display_name: string, status: string, price_amount_minor: ?int, currency: ?string}> rows keyed by product id
     */
    public function identityMap(array $productIds): array;
}
