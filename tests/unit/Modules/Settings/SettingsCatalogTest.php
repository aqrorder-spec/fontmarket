<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Modules\Settings\Config\SettingsCatalog;
use Modules\Settings\Domain\Entities\SettingDefinition;
use Modules\Settings\Domain\Exceptions\SettingKeyNotFound;
use Tests\Support\TestCase;

/**
 * SettingsCatalog: every PRD §13.2 row is present with the documented type
 * and TBD-marked default, no secret definitions, closed registry semantics.
 *
 * @covers \Modules\Settings\Config\SettingsCatalog
 */
final class SettingsCatalogTest extends TestCase
{
    public function testEveryPrd132RowIsPresentInTableOrder(): void
    {
        $this->assertSame(
            [
                'siteName',
                'platformFeePercent',
                'downloadAttemptLimit',
                'downloadUrlTtlSeconds',
                'activePaymentProviders',
                'maintenanceMode',
                'defaultCurrency',
            ],
            SettingsCatalog::keys(),
        );
    }

    public function testSiteNameDefinition(): void
    {
        $definition = SettingsCatalog::definition('siteName');

        $this->assertSame(SettingDefinition::TYPE_STRING, $definition->type);
        $this->assertSame('FontMarket', $definition->default);
        $this->assertSame(191, $definition->maxLength);
        $this->assertSame('Marketplace.siteName', $definition->qualifiedKey());
        $this->assertStringContainsString('DEC-001', $definition->tbd);
    }

    public function testPlatformFeePercentDefinition(): void
    {
        $definition = SettingsCatalog::definition('platformFeePercent');

        $this->assertSame(SettingDefinition::TYPE_DECIMAL, $definition->type);
        $this->assertNull($definition->default); // off by default (TBD DEC-010)
        $this->assertSame(0, $definition->min);
        $this->assertSame(100, $definition->max);
        $this->assertStringContainsString('DEC-010', $definition->tbd);
    }

    public function testDownloadAttemptLimitDefinition(): void
    {
        $definition = SettingsCatalog::definition('downloadAttemptLimit');

        $this->assertSame(SettingDefinition::TYPE_INT, $definition->type);
        $this->assertSame(0, $definition->default); // 0 = uncapped (TBD)
        $this->assertSame(0, $definition->min);
        $this->assertNull($definition->max);
    }

    public function testDownloadUrlTtlSecondsDefinition(): void
    {
        $definition = SettingsCatalog::definition('downloadUrlTtlSeconds');

        $this->assertSame(SettingDefinition::TYPE_INT, $definition->type);
        $this->assertSame(300, $definition->default); // TBD
        $this->assertSame(30, $definition->min);
        $this->assertSame(3600, $definition->max);
    }

    public function testActivePaymentProvidersDefinition(): void
    {
        $definition = SettingsCatalog::definition('activePaymentProviders');

        $this->assertSame(SettingDefinition::TYPE_ARRAY, $definition->type);
        $this->assertSame(['fake'], $definition->default); // TBD DEC-006
        $this->assertStringContainsString('DEC-006', $definition->tbd);
    }

    public function testMaintenanceModeDefinition(): void
    {
        $definition = SettingsCatalog::definition('maintenanceMode');

        $this->assertSame(SettingDefinition::TYPE_BOOL, $definition->type);
        $this->assertFalse($definition->default);
    }

    public function testDefaultCurrencyDefinition(): void
    {
        $definition = SettingsCatalog::definition('defaultCurrency');

        $this->assertSame(SettingDefinition::TYPE_STRING, $definition->type);
        $this->assertSame('USD', $definition->default); // TBD DEC-008
        $this->assertSame(SettingsCatalog::CURRENCIES, $definition->allowList);
        $this->assertSame(['IDR', 'USD'], $definition->allowList, 'owner decision 2026-12-22: IDR/USD; EUR removed');
    }

    public function testNoDefinitionIsSecret(): void
    {
        foreach (SettingsCatalog::definitions() as $definition) {
            $this->assertFalse($definition->isSecret, sprintf('%s must never be secret', $definition->key));
        }
    }

    public function testUnknownKeyThrows(): void
    {
        $this->expectException(SettingKeyNotFound::class);
        $this->expectExceptionMessage('paymentProviderApiKey');

        SettingsCatalog::definition('paymentProviderApiKey');
    }

    public function testHasDistinguishesCatalogKeys(): void
    {
        $this->assertTrue(SettingsCatalog::has('siteName'));
        $this->assertFalse(SettingsCatalog::has('awsSecretKey')); // secrets never enter the catalog
    }

    public function testValidationRulesCoverEveryCatalogKey(): void
    {
        $rules = SettingsCatalog::validationRules();

        foreach (SettingsCatalog::keys() as $key) {
            $this->assertArrayHasKey($key, $rules, sprintf('missing CI4 rule for %s', $key));
            $this->assertNotSame('', $rules[$key]['rules']);
        }

        $this->assertSame('required|in_list[IDR,USD]', $rules['defaultCurrency']['rules']);
    }
}
