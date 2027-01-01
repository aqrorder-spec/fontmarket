<?php

declare(strict_types=1);

namespace Common\Marketplace;

use Common\Authorization\ActorContext;
use Common\Contracts\MarketplaceNavigationInterface;

/**
 * The pruned-deployment fallback for the navigation projection: when the
 * Settings module tree is absent there is no operating-mode plane, so
 * the seller navigation stays HIDDEN (no links). Hiding is never
 * enforcement — the guards fail closed where wired (FailClosedMarketplace
 * carries that half) — so an empty projection is the safe posture, never
 * a rendered link into an ungated area, and never a 500 on page render.
 */
final class HiddenMarketplaceNavigation implements MarketplaceNavigationInterface
{
    public function sellerEntries(ActorContext $actor): array
    {
        return [];
    }
}
