<?php

declare(strict_types=1);

namespace Common\Contracts;

use Common\Authorization\ActorContext;
use Common\Marketplace\NavigationEntry;

/**
 * The marketplace seller-surface navigation projection (MOM-04; the
 * SSOT §13 step: "Register settings pages with required capabilities and
 * permissions"). The Settings module owns the implementation; consumers
 * (the Identity account surface today) resolve it through the kernel
 * binding and never import Settings internals (the ADR-0011/0012
 * contract-placement pattern).
 *
 * Visibility is UX, never enforcement: hidden pages keep their routes,
 * and the capability guards remain the authoritative gate.
 *
 * @see \Common\Marketplace\FailClosedMarketplace for the pruned-deployment guards.
 */
interface MarketplaceNavigationInterface
{
    /**
     * The seller-area navigation entries visible to this actor: pages
     * whose capability resolves enabled AND whose permission the actor's
     * snapshot carries. Guests and permissionless actors see none.
     *
     * @return list<NavigationEntry>
     */
    public function sellerEntries(ActorContext $actor): array;
}
