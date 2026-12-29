<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Settings\Application\SettingsService;
use Modules\Settings\Domain\Exceptions\InvalidSettingValue;
use Modules\Settings\Domain\Exceptions\SettingKeyNotFound;
use Modules\Settings\Infrastructure\Stores\ArraySettingStore;
use Modules\Settings\Infrastructure\Stores\VendorSettingStore;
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

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the setting write and its audit
    // row share ONE boundary — a failing audit write rolls the setting
    // back. Runs through a DB-BACKED store double (the vendor settings
    // package writes through its own connection, unreachable from db() in
    // the tests lane — the double writes through the SHARED tests
    // connection so the AtomicTransaction rollback is physical).
    // ----------------------------------------------------------------

    public function testAFailedAuditRowRollsTheSettingBack(): void
    {
        $service = new SettingsService(new LaneSettingStore(), new ThrowingSettingsAuditWriter());

        try {
            $service->update($this->admin(), 'siteName', 'Should Not Land', 'boundary lane');
            self::fail('The failing audit write must roll the setting back.');
        } catch (\RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        // The physical truth on the shared tests connection: no settings
        // row for the key when its audit row could not land.
        self::assertSame(
            0,
            db()->table('settings')->where('key', 'siteName')->countAllResults(),
            'PM5-ADM-01: the setting write rolls back with its audit row.',
        );
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the update owns its permission —
    // ADMIN_SETTINGS_MANAGE at the service boundary, from the actor
    // context (a bare actorId carries no groups).
    // ----------------------------------------------------------------

    public function testABuyerActorIsRefusedAtTheServiceBoundary(): void
    {
        $buyer = new ActorContext(
            21,
            'buyer@example.test',
            ['buyer'],
            [Permissions::CHECKOUT_EXECUTE],
            'req_settings_gate',
        );

        $service = new SettingsService(new ArraySettingStore(), new SpyAuditWriter());

        $this->expectException(AuthorizationDeniedException::class);

        $service->update($buyer, 'siteName', 'Buyer Wrote This', 'no gate');
    }

    public function testUpdateIsReadThroughOnNextCall(): void
    {
        $this->service->update($this->admin(), 'siteName', 'Font Bazaar', 'rebrand');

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

        $this->service->update($this->admin(), 'siteName', '   ', 'rename');
    }

    public function testUpdateSiteNameTooLongThrows(): void
    {
        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('longer than 191');

        $this->service->update($this->admin(), 'siteName', str_repeat('a', 192), 'rename');
    }

    public function testPlatformFeePercentEmptyMeansOff(): void
    {
        $this->service->update($this->admin(), 'platformFeePercent', '', 'disable fee');

        $this->assertNull($this->service->platformFeePercent());
        $this->assertNull($this->store->raw()['Marketplace.platformFeePercent']);
    }

    public function testPlatformFeePercentRoundTripsAsFloatWithDecimalStorage(): void
    {
        $this->service->update($this->admin(), 'platformFeePercent', '12.5', 'set fee');

        $this->assertSame(12.5, $this->service->platformFeePercent());
        $this->assertSame('12.50', $this->store->raw()['Marketplace.platformFeePercent']);
    }

    public function testPlatformFeePercentBounds(): void
    {
        $this->service->update($this->admin(), 'platformFeePercent', 0, 'floor');   // 0 is allowed
        $this->service->update($this->admin(), 'platformFeePercent', 100, 'cap');  // 100 is allowed

        foreach (['-0.01', 100.01, 125, 'abc', true] as $bad) {
            try {
                $this->service->update($this->admin(), 'platformFeePercent', $bad, 'invalid');
                $this->fail(sprintf('platformFeePercent "%s" must be rejected', var_export($bad, true)));
            } catch (InvalidSettingValue $invalid) {
                $this->assertStringContainsString('platformFeePercent', $invalid->getMessage());
            }
        }
    }

    public function testDownloadUrlTtlSecondsBounds(): void
    {
        $this->service->update($this->admin(), 'downloadUrlTtlSeconds', 30, 'floor');
        $this->assertSame(30, $this->service->downloadUrlTtlSeconds());

        $this->service->update($this->admin(), 'downloadUrlTtlSeconds', 3600, 'cap');
        $this->assertSame(3600, $this->service->downloadUrlTtlSeconds());

        foreach ([29, 3601, 300.5, ''] as $bad) {
            try {
                $this->service->update($this->admin(), 'downloadUrlTtlSeconds', $bad, 'invalid');
                $this->fail(sprintf('ttl "%s" must be rejected', var_export($bad, true)));
            } catch (InvalidSettingValue $invalid) {
                $this->assertStringContainsString('downloadUrlTtlSeconds', $invalid->getMessage());
            }
        }
    }

    public function testDownloadAttemptLimitZeroMeansUncapped(): void
    {
        $this->service->update($this->admin(), 'downloadAttemptLimit', 0, 'uncap');
        $this->assertSame(0, $this->service->downloadAttemptLimit());

        $this->service->update($this->admin(), 'downloadAttemptLimit', '5', 'cap attempts');
        $this->assertSame(5, $this->service->downloadAttemptLimit());

        $this->expectException(InvalidSettingValue::class);
        $this->service->update($this->admin(), 'downloadAttemptLimit', -1, 'invalid');
    }

    public function testDefaultCurrencyAllowList(): void
    {
        $this->service->update($this->admin(), 'defaultCurrency', 'IDR', 'localize');

        $this->assertSame('IDR', $this->service->defaultCurrency());

        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('IDR, USD');

        $this->service->update($this->admin(), 'defaultCurrency', 'XXX', 'invalid');
    }

    public function testActivePaymentProvidersAcceptsCommaStringAndArray(): void
    {
        $this->service->update($this->admin(), 'activePaymentProviders', 'fake,xendit', 'enable xendit');
        $this->assertSame(['fake', 'xendit'], $this->service->activePaymentProviders());

        $this->service->update($this->admin(), 'activePaymentProviders', ['stripe'], 'swap to stripe');
        $this->assertSame(['stripe'], $this->service->activePaymentProviders());
    }

    public function testActivePaymentProvidersRejectsEmptyDuplicatesAndJunk(): void
    {
        foreach ([[], '', 'fake,fake', [42], ['   ']] as $bad) {
            try {
                $this->service->update($this->admin(), 'activePaymentProviders', $bad, 'invalid');
                $this->fail(sprintf('providers %s must be rejected', var_export($bad, true)));
            } catch (InvalidSettingValue $invalid) {
                $this->assertStringContainsString('activePaymentProviders', $invalid->getMessage());
            }
        }
    }

    public function testMaintenanceModeCoercion(): void
    {
        $this->service->update($this->admin(), 'maintenanceMode', '1', 'turn on');
        $this->assertTrue($this->service->maintenanceMode());

        $this->service->update($this->admin(), 'maintenanceMode', '0', 'turn off');
        $this->assertFalse($this->service->maintenanceMode());

        $this->expectException(InvalidSettingValue::class);
        $this->service->update($this->admin(), 'maintenanceMode', 'maybe', 'invalid');
    }

    public function testUpdateUnknownKeyThrows(): void
    {
        $this->expectException(SettingKeyNotFound::class);
        $this->expectExceptionMessage('stripeSecretKey');

        $this->service->update($this->admin(), 'stripeSecretKey', 'nope', 'never');
    }

    public function testUpdateWithoutReasonThrows(): void
    {
        $this->expectException(InvalidSettingValue::class);
        $this->expectExceptionMessage('alasan');

        $this->service->update($this->admin(), 'siteName', 'Name', '  ');
    }

    public function testUpdateAuditsActorOldNewAndReason(): void
    {
        $this->service->update($this->admin(), 'siteName', 'Font Bazaar', 'rebrand');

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
        $this->service->update($this->admin(), 'defaultCurrency', 'IDR', 'currency switch');
        $this->service->update($this->admin(), 'maintenanceMode', '1', 'maintenance window');

        $this->assertSame(['settings.updated', 'settings.updated'], $this->audit->actions());
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the update takes the ACTOR
     * CONTEXT — the admin actor carrying ADMIN_SETTINGS_MANAGE (the
     * service owns the gate now).
     */
    private function admin(): ActorContext
    {
        return new ActorContext(
            7,
            'admin@example.test',
            ['admin'],
            [Permissions::ADMIN_SETTINGS_MANAGE],
            'req_settings_unit',
        );
    }
}

/**
 * PM5-REM-02 boundary lane double: the audit write dies on record().
 */
final class ThrowingSettingsAuditWriter implements AuditWriterInterface
{
    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        throw new \RuntimeException('audit_logs insert failed (boundary lane)');
    }
}

/**
 * PM5-REM-02 boundary lane double: a SettingStoreInterface writing through
 * the SHARED tests connection (the vendor package's store lands on its own
 * connection — unreachable from db() in the tests lane). The
 * AtomicTransaction rollback is thereby PHYSICAL for the lane.
 */
final class LaneSettingStore implements \Modules\Settings\Application\Contracts\SettingStoreInterface
{
    public function has(string $key): bool
    {
        return db()->table('settings')->where('key', $this->bareKey($key))->countAllResults() > 0;
    }

    public function get(string $key): mixed
    {
        $row = db()->table('settings')->select('value')->where('key', $this->bareKey($key))->get()->getRowArray();

        return $row === null ? null : $row['value'];
    }

    public function set(string $key, mixed $value): void
    {
        // created_at/updated_at are NOT NULL on db_settings — the raw
        // table insert must carry them (a fixture hole the targeted run
        // exposed; PM4 lesson-5 pattern).
        db()->table('settings')->insert([
            'class'      => 'Marketplace',
            'key'        => $this->bareKey($key),
            'value'      => (string) $value,
            'type'       => 'string',
            'created_at' => '2026-12-29 12:00:00',
            'updated_at' => '2026-12-29 12:00:00',
        ]);
    }

    private function bareKey(string $key): string
    {
        $parts = explode('.', $key, 2);

        return $parts[1] ?? $parts[0];
    }
}
