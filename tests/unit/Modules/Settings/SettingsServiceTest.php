<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Modules\Settings\Application\SettingsService;
use Modules\Settings\Domain\Exceptions\InvalidSettingValue;
use Modules\Settings\Domain\Exceptions\SettingKeyNotFound;
use Modules\Settings\Infrastructure\Stores\ArraySettingStore;
use Tests\Support\Settings\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * SettingsService: typed getters with catalog defaults, validated +
 * audited updates (ArraySettingStore directly, module class reused — no
 * container needed in the unit lane).
 *
 * @covers \Modules\Settings\Application\SettingsService
 */
final class SettingsServiceTest extends TestCase
{
    private ArraySettingStore $store;
    private SpyAuditWriter $audit;
    private SettingsService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store   = new ArraySettingStore();
        $this->audit  = new SpyAuditWriter();
        $this->service = new SettingsService($this->store, $this->audit);
    }

    public function testTypedGettersReturnCatalogDefaults(): void
    {
        $this->assertSame('FontMarket', $this->service->siteName());
        $this->assertNull($this->service->platformFeePercent());
        $this->assertSame(0, $this->service->downloadAttemptLimit());
        $this->assertSame(300, $this->service->downloadUrlTtlSeconds());
        $this->assertSame(['fake'], $this->service->activePaymentProviders());
        $this->assertFalse($this->service->maintenanceMode());
        $this->assertSame('USD', $this->service->defaultCurrency());
    }

    public function testUpdateIsReadThroughOnNextCall(): void
    {
        $this->service->update('siteName', 'Font Bazaar', 7, 'rebrand');

        $this->assertSame('Font Bazaar', $this->service->siteName());
        $this->assertSame('Font Bazaar', $this->store->raw()['Marketplace.siteName']);
    }

    public function testValuesAreReadThroughEachCallWithoutCache(): void
    {
        // A direct store write (e.g. another process) is visible immediately:
        // documented no-cache posture.
        $this->store->set('Marketplace.siteName', 'Patched Name');

        $this->assertSame('Patched Name', $this->service->siteName());
    }

    public function testUpdateSiteNameEmptyThrows(): void
    {
        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('siteName');

        $this->service->update('siteName', '   ', 7, 'rename');
    }

    public function testUpdateSiteNameTooLongThrows(): void
    {
        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('longer than 191');

        $this->service->update('siteName', str_repeat('a', 192), 7, 'rename');
    }

    public function testPlatformFeePercentEmptyMeansOff(): void
    {
        $this->service->update('platformFeePercent', '', 7, 'disable fee');

        $this->assertNull($this->service->platformFeePercent());
        $this->assertNull($this->store->raw()['Marketplace.platformFeePercent']);
    }

    public function testPlatformFeePercentRoundTripsAsFloatWithDecimalStorage(): void
    {
        $this->service->update('platformFeePercent', '12.5', 7, 'set fee');

        $this->assertSame(12.5, $this->service->platformFeePercent());
        $this->assertSame('12.50', $this->store->raw()['Marketplace.platformFeePercent']);
    }

    public function testPlatformFeePercentBounds(): void
    {
        $this->service->update('platformFeePercent', 0, 7, 'floor');   // 0 is allowed
        $this->service->update('platformFeePercent', 100, 7, 'cap');  // 100 is allowed

        foreach (['-0.01', 100.01, 125, 'abc', true] as $bad) {
            try {
                $this->service->update('platformFeePercent', $bad, 7, 'invalid');
                $this->fail(sprintf('platformFeePercent "%s" must be rejected', var_export($bad, true)));
            } catch (InvalidSettingValue $invalid) {
                $this->assertStringContainsString('platformFeePercent', $invalid->getMessage());
            }
        }
    }

    public function testDownloadUrlTtlSecondsBounds(): void
    {
        $this->service->update('downloadUrlTtlSeconds', 30, 7, 'floor');
        $this->assertSame(30, $this->service->downloadUrlTtlSeconds());

        $this->service->update('downloadUrlTtlSeconds', 3600, 7, 'cap');
        $this->assertSame(3600, $this->service->downloadUrlTtlSeconds());

        foreach ([29, 3601, 300.5, ''] as $bad) {
            try {
                $this->service->update('downloadUrlTtlSeconds', $bad, 7, 'invalid');
                $this->fail(sprintf('ttl "%s" must be rejected', var_export($bad, true)));
            } catch (InvalidSettingValue $invalid) {
                $this->assertStringContainsString('downloadUrlTtlSeconds', $invalid->getMessage());
            }
        }
    }

    public function testDownloadAttemptLimitZeroMeansUncapped(): void
    {
        $this->service->update('downloadAttemptLimit', 0, 7, 'uncap');
        $this->assertSame(0, $this->service->downloadAttemptLimit());

        $this->service->update('downloadAttemptLimit', '5', 7, 'cap attempts');
        $this->assertSame(5, $this->service->downloadAttemptLimit());

        $this->expectException(InvalidSettingValue::class);
        $this->service->update('downloadAttemptLimit', -1, 7, 'invalid');
    }

    public function testDefaultCurrencyAllowList(): void
    {
        $this->service->update('defaultCurrency', 'IDR', 7, 'localize');

        $this->assertSame('IDR', $this->service->defaultCurrency());

        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('USD, IDR, EUR');

        $this->service->update('defaultCurrency', 'XXX', 7, 'invalid');
    }

    public function testActivePaymentProvidersAcceptsCommaStringAndArray(): void
    {
        $this->service->update('activePaymentProviders', 'fake,xendit', 7, 'enable xendit');
        $this->assertSame(['fake', 'xendit'], $this->service->activePaymentProviders());

        $this->service->update('activePaymentProviders', ['stripe'], 7, 'swap to stripe');
        $this->assertSame(['stripe'], $this->service->activePaymentProviders());
    }

    public function testActivePaymentProvidersRejectsEmptyDuplicatesAndJunk(): void
    {
        foreach ([[], '', 'fake,fake', [42], ['   ']] as $bad) {
            try {
                $this->service->update('activePaymentProviders', $bad, 7, 'invalid');
                $this->fail(sprintf('providers %s must be rejected', var_export($bad, true)));
            } catch (InvalidSettingValue $invalid) {
                $this->assertStringContainsString('activePaymentProviders', $invalid->getMessage());
            }
        }
    }

    public function testMaintenanceModeCoercion(): void
    {
        $this->service->update('maintenanceMode', '1', 7, 'turn on');
        $this->assertTrue($this->service->maintenanceMode());

        $this->service->update('maintenanceMode', '0', 7, 'turn off');
        $this->assertFalse($this->service->maintenanceMode());

        $this->expectException(InvalidSettingValue::class);
        $this->service->update('maintenanceMode', 'maybe', 7, 'invalid');
    }

    public function testUpdateUnknownKeyThrows(): void
    {
        $this->expectException(SettingKeyNotFound::class);
        $this->expectExceptionMessage('stripeSecretKey');

        $this->service->update('stripeSecretKey', 'nope', 7, 'never');
    }

    public function testUpdateWithoutReasonThrows(): void
    {
        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('alasan');

        $this->service->update('siteName', 'Name', 7, '  ');
    }

    public function testUpdateAuditsActorOldNewAndReason(): void
    {
        $this->service->update('siteName', 'Font Bazaar', 7, 'rebrand');

        $records = $this->audit->recordsFor('Marketplace.siteName');
        $this->assertCount(1, $records);
        $this->assertSame('settings.updated', $records[0]['action']);
        $this->assertSame('marketplace_setting', $records[0]['target_type']);

        $context = $records[0]['context'];
        $this->assertSame(7, $context['actor_id']);
        $this->assertSame('rebrand', $context['reason']);
        $this->assertSame('FontMarket', $context['old_value']); // safe old value (PRD §13.2)
        $this->assertSame('Font Bazaar', $context['new_value']); // safe new value
    }

    public function testEveryChangeIsAudited(): void
    {
        $this->service->update('defaultCurrency', 'EUR', 7, 'currency switch');
        $this->service->update('maintenanceMode', '1', 7, 'maintenance window');

        $this->assertSame(['settings.updated', 'settings.updated'], $this->audit->actions());
    }
}
