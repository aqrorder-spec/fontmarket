<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Common\Marketplace\OperatingMode;
use Modules\Settings\Domain\OperatingMode\InvalidCapabilityDefinition;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapability;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Domain\OperatingMode\UnknownCapability;
use Tests\Support\TestCase;

/**
 * The MOM-01 code-defined capability registry (the SSOT §4.1): keys
 * inventory the ACTUAL module surfaces (never invented for absent
 * surfaces), the committed graph is coherent, the dependency validators
 * fail closed on every mutation, and seller capabilities are
 * MULTI_VENDOR-only while refund management survives both modes.
 *
 * @covers \Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry
 * @covers \Modules\Settings\Domain\OperatingMode\MarketplaceCapability
 * @covers \Modules\Settings\Domain\OperatingMode\UnknownCapability
 * @covers \Modules\Settings\Domain\OperatingMode\InvalidCapabilityDefinition
 */
final class MarketplaceCapabilityRegistryTest extends TestCase
{
    public function testTheCommittedRegistryIsExactlyTheSevenInventoriedSurfaces(): void
    {
        $this->assertSame(
            [
                'seller_management',
                'seller_onboarding',
                'seller_product_submission',
                'seller_product_approval',
                'commission_management',
                'seller_payout',
                'refund_management',
            ],
            MarketplaceCapabilityRegistry::keys(),
        );

        // Every entry names a real module surface — no invented keys for
        // modules that do not exist.
        foreach (MarketplaceCapabilityRegistry::all() as $capability) {
            $this->assertContains($capability->domain, ['Creator', 'Catalog', 'Finance', 'Checkout']);
        }

        $this->assertSame('Creator', MarketplaceCapabilityRegistry::get('seller_management')->domain);
        $this->assertSame('Catalog', MarketplaceCapabilityRegistry::get('seller_product_submission')->domain);
        $this->assertSame('Finance', MarketplaceCapabilityRegistry::get('seller_payout')->domain);
        $this->assertSame('Checkout', MarketplaceCapabilityRegistry::get('refund_management')->domain);
    }

    public function testTheCommittedRegistryValidates(): void
    {
        MarketplaceCapabilityRegistry::validateGraph();
        $this->addToAssertionCount(1); // reaching here is the assertion
        $this->assertSame('1.0', MarketplaceCapabilityRegistry::REGISTRY_VERSION);
    }

    public function testSellerCapabilitiesAreMultiVendorOnlyAndOffUnderSingleVendor(): void
    {
        $sellerKeys = [
            'seller_management',
            'seller_onboarding',
            'seller_product_submission',
            'seller_product_approval',
            'commission_management',
            'seller_payout',
        ];

        foreach ($sellerKeys as $key) {
            $capability = MarketplaceCapabilityRegistry::get($key);
            $this->assertSame([OperatingMode::MULTI_VENDOR], $capability->allowedModes, $key);
            $this->assertTrue($capability->defaultFor(OperatingMode::MULTI_VENDOR), $key);
            $this->assertFalse(MarketplaceCapabilityRegistry::defaultFor($key, OperatingMode::SINGLE_VENDOR), $key);
        }

        // Refund management is the only surface that survives both modes
        // (order refunds predate marketplace semantics).
        $refund = MarketplaceCapabilityRegistry::get('refund_management');
        $this->assertSame([OperatingMode::SINGLE_VENDOR, OperatingMode::MULTI_VENDOR], $refund->allowedModes);
        $this->assertTrue($refund->defaultFor(OperatingMode::SINGLE_VENDOR));
        $this->assertTrue($refund->defaultFor(OperatingMode::MULTI_VENDOR));
    }

    public function testThePayoutPrerequisiteChainIsTheSsotExample(): void
    {
        $payout = MarketplaceCapabilityRegistry::get('seller_payout');

        $this->assertSame(['seller_management', 'commission_management'], $payout->requires);
        $this->assertSame('critical', $payout->risk);
        $this->assertSame('finance.payouts.manage', $payout->permissions[0]);

        $onboarding = MarketplaceCapabilityRegistry::get('seller_onboarding');
        $this->assertSame(['seller_management'], $onboarding->requires);
    }

    public function testUnknownCapabilityKeyFailsClosed(): void
    {
        $this->assertFalse(MarketplaceCapabilityRegistry::has('invented_surface'));

        $this->expectException(UnknownCapability::class);
        $this->expectExceptionMessage('code-defined');
        MarketplaceCapabilityRegistry::get('invented_surface');
    }

    public function testUnknownRequirementIsRejected(): void
    {
        $entries = MarketplaceCapabilityRegistry::all();
        $entries['seller_management'] = self::redefine($entries['seller_management'], ['requires' => ['no_such_capability']]);

        $this->expectException(InvalidCapabilityDefinition::class);
        $this->expectExceptionMessage('no_such_capability');
        MarketplaceCapabilityRegistry::validateEntries($entries);
    }

    public function testModeForbiddenRequirementIsRejected(): void
    {
        // refund_management is allowed in SINGLE_VENDOR, but a mode-blind
        // seller dependency makes it mode-forbidden in that mode.
        $entries = MarketplaceCapabilityRegistry::all();
        $entries['refund_management'] = self::redefine($entries['refund_management'], ['requires' => ['seller_management']]);

        $this->expectException(InvalidCapabilityDefinition::class);
        $this->expectExceptionMessage('SINGLE_VENDOR');
        MarketplaceCapabilityRegistry::validateEntries($entries);
    }

    public function testIncompleteDefaultsAreRejected(): void
    {
        $entries = MarketplaceCapabilityRegistry::all();
        $entries['refund_management'] = self::redefine(
            $entries['refund_management'],
            ['default_by_mode' => ['MULTI_VENDOR' => true]], // SINGLE_VENDOR default missing
        );

        $this->expectException(InvalidCapabilityDefinition::class);
        $this->expectExceptionMessage('lacks a default');
        MarketplaceCapabilityRegistry::validateEntries($entries);
    }

    public function testCircularDependenciesAreRejected(): void
    {
        $entries = MarketplaceCapabilityRegistry::all();
        $entries['seller_management'] = self::redefine(
            $entries['seller_management'],
            ['requires' => ['seller_payout']],
        );

        $this->expectException(InvalidCapabilityDefinition::class);
        $this->expectExceptionMessage('circular');
        MarketplaceCapabilityRegistry::validateEntries($entries);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private static function redefine(MarketplaceCapability $capability, array $overrides): MarketplaceCapability
    {
        return MarketplaceCapability::fromDefinition($capability->key, array_merge([
            'domain' => $capability->domain,
            'allowed_modes' => array_map(static fn (OperatingMode $mode): string => $mode->value, $capability->allowedModes),
            'default_by_mode' => $capability->defaultByMode,
            'requires' => $capability->requires,
            'risk' => $capability->risk,
            'disable_strategy' => $capability->disableStrategy,
            'permissions' => $capability->permissions,
        ], $overrides));
    }
}
