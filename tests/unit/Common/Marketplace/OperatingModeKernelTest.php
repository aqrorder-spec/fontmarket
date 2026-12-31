<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Marketplace;

use Common\Marketplace\CapabilityDecision;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\InvalidOperatingMode;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Tests\Support\TestCase;

/**
 * The MOM-01 kernel types (the SSOT §3/§4.3/§7.5): the operating-mode enum
 * (arbitrary strings forbidden, unknown values fail closed), the structured
 * capability decision (never a bare boolean — the reason, mode, config
 * version and missing prerequisites travel with the verdict), and the
 * guard's typed refusal with stable error codes.
 *
 * @covers \Common\Marketplace\OperatingMode
 * @covers \Common\Marketplace\InvalidOperatingMode
 * @covers \Common\Marketplace\CapabilityDecision
 * @covers \Common\Marketplace\CapabilityException
 * @covers \Common\Marketplace\MarketplaceKeys
 */
final class OperatingModeKernelTest extends TestCase
{
    public function testBothModesParseAndRoundTrip(): void
    {
        $single = OperatingMode::fromStored('SINGLE_VENDOR');
        $multi  = OperatingMode::fromStored('MULTI_VENDOR');

        $this->assertSame(OperatingMode::SINGLE_VENDOR, $single);
        $this->assertSame(OperatingMode::MULTI_VENDOR, $multi);
        $this->assertSame('MULTI_VENDOR', $multi->value);
        $this->assertSame([OperatingMode::cases()], [array_values(OperatingMode::cases())]);
        $this->assertCount(2, OperatingMode::cases());
    }

    public function testArbitraryModeStringFailsClosed(): void
    {
        foreach (['multi_vendor', 'MULTI', 'single', '', 'SINGLE '] as $raw) {
            try {
                OperatingMode::fromStored($raw);
                $this->fail(sprintf('mode string "%s" must be rejected', $raw));
            } catch (InvalidOperatingMode $e) {
                $this->assertStringContainsString($raw, $e->getMessage());
            }
        }
    }

    public function testDecisionCarriesTheVerdictAndItsWhy(): void
    {
        $decision = new CapabilityDecision(
            'seller_payout',
            false,
            CapabilityDecision::DISABLED_MISSING_PREREQUISITE,
            OperatingMode::MULTI_VENDOR,
            4,
            ['commission_management'],
        );

        $this->assertFalse($decision->enabled);
        $this->assertSame('seller_payout', $decision->key);
        $this->assertSame(CapabilityDecision::DISABLED_MISSING_PREREQUISITE, $decision->reason);
        $this->assertSame(OperatingMode::MULTI_VENDOR, $decision->operatingMode);
        $this->assertSame(4, $decision->configVersion);
        $this->assertSame(['commission_management'], $decision->missingRequirements);
        $this->assertTrue($decision->isKnown());
    }

    public function testTheSevenReasonsAreStableAndDistinct(): void
    {
        $reasons = [
            CapabilityDecision::ENABLED_BY_MODE_DEFAULT,
            CapabilityDecision::ENABLED_BY_APPROVED_OVERRIDE,
            CapabilityDecision::DISABLED_BY_OPERATING_MODE,
            CapabilityDecision::DISABLED_BY_CONFIGURATION,
            CapabilityDecision::DISABLED_MISSING_PREREQUISITE,
            CapabilityDecision::DISABLED_BY_POLICY,
            CapabilityDecision::UNKNOWN_CAPABILITY,
        ];

        $this->assertCount(7, array_unique($reasons));
        $unknown = new CapabilityDecision('nope', false, CapabilityDecision::UNKNOWN_CAPABILITY, OperatingMode::MULTI_VENDOR, 0);
        $this->assertFalse($unknown->isKnown());
    }

    public function testUnknownCapabilityRefusalCarriesTheStableCode(): void
    {
        $e = CapabilityException::unknownCapability('seller_onboarding');

        $this->assertSame(CapabilityException::CAPABILITY_UNKNOWN, $e->errorCode);
        $this->assertFalse($e->decision->enabled);
        $this->assertFalse($e->decision->isKnown());
        $this->assertStringContainsString('seller_onboarding', $e->getMessage());
        $this->assertStringContainsString('failing closed', $e->getMessage());
    }

    public function testDisabledRefusalDistinguishesPrerequisiteFromPolicyCodes(): void
    {
        $prereq = CapabilityException::disabled(new CapabilityDecision(
            'seller_payout',
            false,
            CapabilityDecision::DISABLED_MISSING_PREREQUISITE,
            OperatingMode::MULTI_VENDOR,
            2,
            ['seller_management'],
        ));
        $this->assertSame(CapabilityException::CAPABILITY_PREREQUISITE_MISSING, $prereq->errorCode);
        $this->assertStringContainsString('missing: seller_management', $prereq->getMessage());

        $mode = CapabilityException::disabled(new CapabilityDecision(
            'seller_onboarding',
            false,
            CapabilityDecision::DISABLED_BY_OPERATING_MODE,
            OperatingMode::SINGLE_VENDOR,
            3,
        ));
        $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $mode->errorCode);
        $this->assertStringContainsString('mode SINGLE_VENDOR', $mode->getMessage());
    }

    public function testConfigMissingRefusalPointsAtTheMigration(): void
    {
        $e = CapabilityException::configMissing(MarketplaceKeys::FONTMARKET);

        $this->assertSame(CapabilityException::CONFIG_MISSING, $e->errorCode);
        $this->assertStringContainsString(MarketplaceKeys::FONTMARKET, $e->getMessage());
        $this->assertStringContainsString('MOM-02', $e->getMessage());
        $this->assertSame(MarketplaceKeys::FONTMARKET, 'fontmarket');
        $this->assertSame(MarketplaceKeys::SCOPE_GLOBAL, 'GLOBAL');
    }
}
