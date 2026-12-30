<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use Common\Authorization\ActorContext;
use CodeIgniter\Settings\Config\Settings as VendorSettingsConfig;
use CodeIgniter\Settings\Settings as VendorSettings;
use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Settings\Application\Contracts\SettingStoreInterface;
use Modules\Settings\Application\SettingsService;
use Modules\Settings\Config\SettingsCatalog;
use Modules\Settings\Domain\Exceptions\InvalidSettingValue;
use Tests\Support\Settings\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * W5 settings persistence lane (session-13; implementation-audit blocker
 * #6 "Settings persistence — BLOCKED pending code-level service
 * inspection"; docs/audit/README.md disposition):
 *
 * Persistence is the codeigniter4/settings vendor package — its own
 * `settings` table via the vendor migration (applied by the same shared
 * once-migration / `spark migrate --all` gate chain; the module owns no
 * migration by design, SettingStoreInterface docblock). The phpunit lane
 * binds the ARRAY handler globally (app/Config/Settings.php testing
 * override), so the DATABASE handler — the production persistence
 * surface — is exercised HERE, explicitly:
 *
 *  - the vendor settings table exists on the migrated test schema;
 *  - set → a FRESH vendor Settings instance (new handler = the closest
 *    in-process approximation of a process restart) reads the persisted
 *    value back; overwrite and unset are visible to the next instance;
 *  - the typed module SettingsService runs over a persistent store (the
 *    same get/set calls VendorSettingStore makes) and an update survives
 *    a full service + handler re-instantiation, with the audit row
 *    recorded and catalog validation still enforced.
 *
 * MySQL-specific proof rides the CI migration gate (phpunit is SQLite by
 * design — MEMORY session-10/11 note).
 *
 * @covers SET (persistence semantics)
 */
final class SettingsDatabasePersistenceTest extends TestCase
{
    use DatabaseTestTrait;

    protected $DBGroup    = 'tests';
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;
    protected $seed        = '';

    protected function setUp(): void
    {
        parent::setUp();

        // The settings table is shared process-wide; only this lane writes
        // it (the global testing handler is array), but stay deterministic.
        db()->table('settings')->emptyTable();
    }

    protected function tearDown(): void
    {
        db()->table('settings')->emptyTable();

        parent::tearDown();
    }

    public function testVendorSettingsTableExistsOnTheMigratedSchema(): void
    {
        // The vendor migration (CreateSettingsTable + AddContextColumn +
        // ConvertSqlsrvValueColumn) is part of the shared once-migration
        // (namespace null = all namespaces — same as spark migrate --all).
        $this->assertTrue(
            db()->tableExists('settings'),
            'the codeigniter4/settings vendor table must exist on the migrated test schema',
        );
    }

    public function testValueSurvivesFreshHandlerInstanceRestartSemantics(): void
    {
        $first = self::vendorSettings();

        $first->set('Marketplace.siteName', 'Persisted Market');

        // Fresh service + fresh DatabaseHandler: reads go back to the DB,
        // not to any in-process array.
        $fresh = self::vendorSettings();

        $this->assertSame('Persisted Market', $fresh->get('Marketplace.siteName'));
    }

    public function testOverwriteAndUnsetAreVisibleToTheNextInstance(): void
    {
        self::vendorSettings()->set('Marketplace.siteName', 'First');
        self::vendorSettings()->set('Marketplace.siteName', 'Second');

        $this->assertSame('Second', self::vendorSettings()->get('Marketplace.siteName'));

        // Vendor null semantics: setting null removes the stored row —
        // the catalog default then applies on the next read.
        self::vendorSettings()->set('Marketplace.siteName', null);

        $this->assertNull(self::vendorSettings()->get('Marketplace.siteName'));
    }

    public function testTypedServiceUpdateSurvivesFullServiceReinstantiation(): void
    {
        $service = new SettingsService(self::persistentStore(), new SpyAuditWriter());

        $service->update(self::admin(), 'siteName', 'Reboot Survivor', 'w5 persistence lane');

        // Full re-instantiation: new service, new store adapter, NEW vendor
        // Settings + DatabaseHandler (a "process restart" in miniature).
        $restarted = new SettingsService(self::persistentStore(), new SpyAuditWriter());

        $this->assertSame('Reboot Survivor', $restarted->siteName());
    }

    public function testTypedServiceOverPersistentStoreStillValidatesAndAudits(): void
    {
        $audit  = new SpyAuditWriter();
        $service = new SettingsService(self::persistentStore(), $audit);

        $service->update(self::admin(), 'siteName', 'Audited Change', 'w5 audit lane');

        $this->assertCount(1, $audit->records);
        $this->assertSame('settings.updated', $audit->records[0]['action']);
        $this->assertSame('Marketplace.siteName', $audit->records[0]['target_id']);

        // Catalog validation is orthogonal to the storage backend.
        $this->expectException(InvalidSettingValue::class);

        $service->update(self::admin(), 'siteName', '   ', 'must reject blank');
    }

    /**
     * PM7-REM-01 (PM-AUD-07 PM7-SET-06b): the bool setting's round-trip
     * through the REAL DatabaseHandler — maintenanceMode false/true read
     * back STRICTLY typed by a fresh handler (restart semantics). The
     * production persistence for the one setting that can take the
     * storefront down, previously unlaned.
     */
    public function testMaintenanceModeRoundTripsAsBoolThroughTheDatabaseHandler(): void
    {
        self::vendorSettings()->set('Marketplace.maintenanceMode', false);
        $this->assertFalse(self::vendorSettings()->get('Marketplace.maintenanceMode'));

        self::vendorSettings()->set('Marketplace.maintenanceMode', true);

        // Fresh handler: the read goes back to the database.
        $this->assertTrue(self::vendorSettings()->get('Marketplace.maintenanceMode'));
    }

    /**
     * PM7-REM-01 (PM-AUD-07 PM7-SET-06b): the list setting's round-trip
     * through the REAL DatabaseHandler — activePaymentProviders read back
     * as the same ordered list by a fresh handler.
     */
    public function testActivePaymentProvidersRoundTripsAsArrayThroughTheDatabaseHandler(): void
    {
        self::vendorSettings()->set('Marketplace.activePaymentProviders', ['paypal', 'fake']);

        $this->assertSame(
            ['paypal', 'fake'],
            self::vendorSettings()->get('Marketplace.activePaymentProviders'),
        );
    }

    /**
     * A fresh vendor Settings service bound to the DATABASE handler.
     *
     * The vendor base config defaults handlers=['database']; the app
     * override only switches the GLOBAL resolution to array under
     * testing — constructing the service over the base config here
     * exercises exactly the production persistence lane. The
     * DatabaseHandler resolves db_connect() to the aliased test SQLite
     * ('default' group), where the vendor migration already created the
     * settings table.
     */
    private static function vendorSettings(): VendorSettings
    {
        return new VendorSettings(new VendorSettingsConfig());
    }

    /**
     * SettingStoreInterface adapter over a fresh vendor Settings service
     * — the exact get/set/has call surface VendorSettingStore uses.
     */
    private static function persistentStore(): SettingStoreInterface
    {
        $vendor = self::vendorSettings();

        return new class ($vendor) implements SettingStoreInterface {
            public function __construct(private readonly VendorSettings $settings)
            {
            }

            public function has(string $key): bool
            {
                return $this->settings->get($key) !== null;
            }

            public function get(string $key): mixed
            {
                return $this->settings->get($key);
            }

            public function set(string $key, mixed $value): void
            {
                $this->settings->set($key, $value);
            }
        };
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the settings update takes the
     * ACTOR CONTEXT — the lane stages the admin the service gate needs.
     */
    private static function admin(): ActorContext
    {
        return new ActorContext(
            7,
            'admin@example.test',
            ['admin'],
            [\Common\Authorization\Permissions::ADMIN_SETTINGS_MANAGE],
            'req_settings_persistence',
        );
    }
}
