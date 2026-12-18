<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Contracts;

use Modules\Cart\Application\DTO\CartView;

/**
 * Buyer-scoped cart read contract (CHK-001/CHK-002; PRD §6.5): the one read
 * surface behind the cart page. Implementations resolve prices LIVE through
 * the Catalog pricing seam and revalidate purchasability per row — stale
 * lines surface as inactive rows, never silently priced.
 *
 * Consumers: the Cart module presentation layer (and the future Checkout
 * module for its pre-checkout revalidation, until it builds its own
 * snapshot).
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing this
 * signature is not.
 *
 * @covers CHK-001 CHK-002
 */
interface CartReadQueryInterface
{
    /**
     * The user's cart view; total function — an absent/empty cart yields
     * the empty view, never an exception.
     */
    public function forUser(int $userId): CartView;
}
