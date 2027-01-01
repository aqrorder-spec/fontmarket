<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Contracts\CapabilityResolverInterface;
use Common\Marketplace\CapabilityDecision;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\NavigationEntry;
use Modules\Settings\Application\OperatingMode\ProjectSellerNavigation;
use Modules\Settings\Domain\OperatingMode\MarketplacePageRegistry;
use Tests\Support\TestCase;

/**
 * The MOM-04 page registry + navigation projection unit lanes (the SSOT
 * §13 MOM-04 step): the committed page registry inventories exactly the
 * five REAL seller routes with registered capability keys; the projection
 * shows a page only when its capability resolves enabled AND the actor's
 * snapshot carries the permission — resolved in ONE batched decideMany()
 * call over the pages' DISTINCT capability keys (the SSOT performance
 * note: never one query per menu item).
 *
 * @covers \Modules\Settings\Domain\OperatingMode\MarketplacePageRegistry
 * @covers \Modules\Settings\Application\OperatingMode\ProjectSellerNavigation
 */
final class MarketplaceNavigationUnitTest extends TestCase
{
    public function testTheCommittedRegistryIsExactlyTheFiveRealSellerRoutes(): void
    {
        $pages = MarketplacePageRegistry::all();

        $this->assertSame(
            [
                'creator_apply', 'creator_store', 'creator_payout',
                'creator_products', 'creator_assets',
            ],
            array_map(static fn ($page): string => $page->key, $pages),
        );

        $byKey = [];

        foreach ($pages as $page) {
            $byKey[$page->key] = $page;
        }

        // Every href is a REAL route of this repository (Creator/Catalog/Asset).
        $this->assertSame('/creator/apply', $byKey['creator_apply']->href);
        $this->assertSame('/creator/store', $byKey['creator_store']->href);
        $this->assertSame('/creator/payout', $byKey['creator_payout']->href);
        $this->assertSame('/creator/products', $byKey['creator_products']->href);
        $this->assertSame('/creator/assets', $byKey['creator_assets']->href);

        // Capabilities + permissions pair with the capability registry.
        $this->assertSame('seller_onboarding', $byKey['creator_apply']->capabilityKey);
        $this->assertSame('seller_management', $byKey['creator_store']->capabilityKey);
        $this->assertSame('seller_payout', $byKey['creator_payout']->capabilityKey);
        $this->assertSame('seller_product_submission', $byKey['creator_products']->capabilityKey);
        $this->assertSame(Permissions::CREATOR_SELF_READ, $byKey['creator_apply']->permission);
        $this->assertSame(Permissions::FINANCE_PAYOUTS_REQUEST, $byKey['creator_payout']->permission);
        $this->assertSame(Permissions::CATALOG_PRODUCTS_VIEW_OWN, $byKey['creator_products']->permission);
        $this->assertSame(Permissions::ASSETS_UPLOAD, $byKey['creator_assets']->permission);
    }

    public function testTheCommittedRegistryValidates(): void
    {
        MarketplacePageRegistry::validate();
        $this->addToAssertionCount(1); // reaching here is the assertion

        $this->assertSame(
            ['seller_onboarding', 'seller_management', 'seller_payout', 'seller_product_submission'],
            MarketplacePageRegistry::distinctCapabilityKeys(),
        );
    }

    public function testProjectionShowsExactlyTheEnabledPermittedPages(): void
    {
        $resolver = StubResolver::allEnabled();
        $projection = new ProjectSellerNavigation($resolver);

        $entries = $projection->sellerEntries($this->creator());

        $this->assertSame(
            ['creator_apply', 'creator_store', 'creator_payout', 'creator_products', 'creator_assets'],
            array_map(static fn (NavigationEntry $entry): string => $entry->key, $entries),
        );
        $this->assertSame('My products', $entries[3]->label);
        $this->assertSame('/creator/products', $entries[3]->href);

        // ONE batched call, over the DISTINCT keys only (the SSOT
        // performance note).
        $this->assertSame(1, $resolver->decideManyCalls);
        $this->assertSame(
            ['seller_onboarding', 'seller_management', 'seller_payout', 'seller_product_submission'],
            $resolver->lastKeys,
        );
        $this->assertSame(MarketplaceKeys::FONTMARKET, $resolver->lastMarketplaceKey);
    }

    public function testADisabledCapabilityHidesItsPages(): void
    {
        $resolver = StubResolver::withDisabled('seller_product_submission');
        $projection = new ProjectSellerNavigation($resolver);

        $entries = $projection->sellerEntries($this->creator());

        // Both product-submission pages (products + assets) disappear.
        $this->assertSame(
            ['creator_apply', 'creator_store', 'creator_payout'],
            array_map(static fn (NavigationEntry $entry): string => $entry->key, $entries),
        );
    }

    public function testAMissingPermissionHidesThePageThoughEnabled(): void
    {
        $resolver = StubResolver::allEnabled();
        $projection = new ProjectSellerNavigation($resolver);

        // A moderator holds none of the seller permissions.
        $entries = $projection->sellerEntries($this->moderator());

        $this->assertSame([], $entries);
        // Capability availability never implies authorization: the
        // resolver WAS consulted (the mode is on), the filter is the
        // actor's own permission layer.
        $this->assertSame(1, $resolver->decideManyCalls);
    }

    public function testAGuestSeesNothingAndTheResolverIsNotConsulted(): void
    {
        $resolver = StubResolver::allEnabled();
        $projection = new ProjectSellerNavigation($resolver);

        $this->assertSame([], $projection->sellerEntries($this->guest()));
        $this->assertSame(0, $resolver->decideManyCalls);
    }

    public function testAnUnmappedDecisionFailsClosed(): void
    {
        $resolver = StubResolver::allEnabled();
        // A registry/prerequisite drift shape: the capability key itself
        // resolves to nothing (an unmapped decision).
        $resolver->decisions = [];

        $projection = new ProjectSellerNavigation($resolver);

        $this->assertSame([], $projection->sellerEntries($this->creator()));
    }

    private function creator(): ActorContext
    {
        return $this->actorContext(21, ['creator'], [
            Permissions::CREATOR_SELF_READ,
            Permissions::FINANCE_PAYOUTS_REQUEST,
            Permissions::CATALOG_PRODUCTS_VIEW_OWN,
            Permissions::ASSETS_UPLOAD,
        ]);
    }

    private function moderator(): ActorContext
    {
        return $this->actorContext(22, ['moderator'], [
            Permissions::CREATOR_APPLICATIONS_DECIDE,
        ]);
    }

    private function guest(): ActorContext
    {
        return $this->actorContext(null, [], []);
    }
}

/** The stub resolver: records decideMany invocations (the batched-call contract). */
final class StubResolver implements CapabilityResolverInterface
{
    public int $decideManyCalls = 0;

    /** @var list<string>|null */
    public ?array $lastKeys = null;

    public ?string $lastMarketplaceKey = null;

    /** @var array<string, CapabilityDecision> */
    public array $decisions = [];

    public static function allEnabled(): self
    {
        $stub = new self();
        $stub->decisions = [];

        foreach (MarketplacePageRegistry::distinctCapabilityKeys() as $key) {
            $stub->decisions[$key] = new CapabilityDecision($key, true, CapabilityDecision::ENABLED_BY_MODE_DEFAULT, \Common\Marketplace\OperatingMode::MULTI_VENDOR, 1);
        }

        return $stub;
    }

    public static function withDisabled(string $key): self
    {
        $stub = self::allEnabled();
        $stub->decisions[$key] = new CapabilityDecision($key, false, CapabilityDecision::DISABLED_BY_CONFIGURATION, \Common\Marketplace\OperatingMode::MULTI_VENDOR, 2);

        return $stub;
    }

    public function decideMany(string $marketplaceKey, array $capabilityKeys): array
    {
        ++$this->decideManyCalls;
        $this->lastMarketplaceKey = $marketplaceKey;
        $this->lastKeys = $capabilityKeys;

        $result = [];

        foreach ($capabilityKeys as $key) {
            $result[$key] = $this->decisions[$key] ?? new CapabilityDecision($key, false, CapabilityDecision::UNKNOWN_CAPABILITY, \Common\Marketplace\OperatingMode::MULTI_VENDOR, 0);
        }

        return $result;
    }

    public function decide(string $marketplaceKey, string $capabilityKey): CapabilityDecision
    {
        return $this->decideMany($marketplaceKey, [$capabilityKey])[$capabilityKey];
    }
}
