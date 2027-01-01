<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Authorization\ActorContext;
use Common\Contracts\CapabilityResolverInterface;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\NavigationEntry;
use Common\Contracts\MarketplaceNavigationInterface;
use Modules\Settings\Domain\OperatingMode\MarketplacePageRegistry;

/**
 * The seller-surface navigation projection (MOM-04, the SSOT §5
 * "Navigation"): server-side projection from the code-defined page
 * registry + the effective capabilities + the actor's permission
 * snapshot.
 *
 * Resolution is ONE batched decideMany() call over the pages' DISTINCT
 * capability keys (the SSOT performance note: "Resolve a page's
 * capability set in a batch and cache by config/registry version" — the
 * cache half is MOM-07's batch). Visibility is UX ONLY: hidden pages
 * keep their routes and their guards.
 *
 * @covers MOM-04
 */
final class ProjectSellerNavigation implements MarketplaceNavigationInterface
{
    public function __construct(
        private readonly CapabilityResolverInterface $resolver,
    ) {
    }

    public function sellerEntries(ActorContext $actor): array
    {
        // Guests see nothing — the seller area needs an authenticated,
        // permissioned actor.
        if ($actor->userId === null) {
            return [];
        }

        $decisions = $this->resolver->decideMany(
            MarketplaceKeys::FONTMARKET,
            MarketplacePageRegistry::distinctCapabilityKeys(),
        );

        $entries = [];

        foreach (MarketplacePageRegistry::all() as $page) {
            $decision = $decisions[$page->capabilityKey] ?? null;

            // An unmapped decision is a broken registry — fail closed
            // (hide) rather than render an ungated link.
            if ($decision === null || ! $decision->enabled) {
                continue;
            }

            // Capability availability never implies authorization — the
            // permission filter stays the actor's own layer.
            if (! $actor->can($page->permission)) {
                continue;
            }

            $entries[] = new NavigationEntry($page->key, $page->label, $page->href);
        }

        return $entries;
    }
}
