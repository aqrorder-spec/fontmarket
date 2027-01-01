<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\Permissions;
use Common\Marketplace\MarketplaceKeys;
use Modules\Settings\Application\OperatingMode\ProjectSellerNavigation;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Domain\OperatingMode\MarketplaceConfigurationDraft;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * The MOM-04 navigation projection over the REAL migrated schema and the
 * REAL resolver (the SSOT §13 MOM-04 step; acceptance rows A-01/A-02):
 * under the seeded v1 the creator actor sees all five seller entries and
 * the buyer none; under a SINGLE_VENDOR posture the seller surface
 * disappears while shared pages are unaffected (A-01); an approved
 * override hides exactly its capability's pages.
 *
 * @covers MOM-04
 */
final class MarketplaceNavigationIntegrationTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private ProjectSellerNavigation $projection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projection = new ProjectSellerNavigation(
            service('capabilityResolver'),
        );

        $this->restoreBaseline();
    }

    protected function tearDown(): void
    {
        $this->restoreBaseline();

        parent::tearDown();
    }

    public function testUnderTheSeededPostureTheCreatorSeesAllFiveEntries(): void
    {
        $entries = $this->projection->sellerEntries($this->creator());

        $this->assertSame(
            ['creator_apply', 'creator_store', 'creator_payout', 'creator_products', 'creator_assets'],
            array_map(static fn ($entry): string => $entry->key, $entries),
        );
        $this->assertSame('/creator/apply', $entries[0]->href);
        $this->assertSame('My products', $entries[3]->label);
    }

    public function testABuyerSeesNoSellerEntriesUnderTheSameSeed(): void
    {
        $this->assertSame([], $this->projection->sellerEntries($this->buyer()));
    }

    public function testASingleVendorPostureHidesTheWholeSellerSurface(): void
    {
        // Fixture posture (A-01): the real path to SINGLE_VENDOR is the
        // MOM-05/06 transition state machine — this lane pins the
        // projection SEMANTICS, not the transition.
        db()->table('marketplace_settings')->where('id', 1)->update(['operating_mode' => 'SINGLE_VENDOR']);

        $this->assertSame([], $this->projection->sellerEntries($this->creator()));
    }

    public function testAnApprovedOverrideHidesExactlyItsCapabilityPages(): void
    {
        $publisher = new PublishMarketplaceConfiguration(
            new DatabaseMarketplaceConfigurationRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );

        $publisher->handle(
            $this->admin(),
            MarketplaceConfigurationDraft::fromArray([
                'operating_mode' => 'MULTI_VENDOR',
                'overrides'      => [
                    'seller_onboarding' => ['enabled' => false, 'reason' => 'MOM-04 lane: onboarding paused'],
                ],
            ]),
            1,
        );

        $entries = $this->projection->sellerEntries($this->creator());

        // Only the onboarding entry disappears; the other four stay.
        $this->assertSame(
            ['creator_store', 'creator_payout', 'creator_products', 'creator_assets'],
            array_map(static fn ($entry): string => $entry->key, $entries),
        );
    }

    public function testThePrunedDeploymentFallbackHidesEverything(): void
    {
        $fallback = new \Common\Marketplace\HiddenMarketplaceNavigation();

        $this->assertSame([], $fallback->sellerEntries($this->creator()));
    }

    private function creator(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(21, ['creator'], [
            Permissions::CREATOR_SELF_READ,
            Permissions::FINANCE_PAYOUTS_REQUEST,
            Permissions::CATALOG_PRODUCTS_VIEW_OWN,
            Permissions::ASSETS_UPLOAD,
        ]);
    }

    private function buyer(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(22, ['buyer'], [Permissions::CHECKOUT_EXECUTE]);
    }

    private function admin(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(1, ['admin'], [Permissions::ADMIN_SETTINGS_MANAGE]);
    }

    private function restoreBaseline(): void
    {
        db()->table('marketplace_capability_overrides')->emptyTable();
        db()->table('marketplace_setting_versions')->where('version_number >', 1)->delete();
        db()->table('marketplace_settings')->where('id', 1)->update([
            'operating_mode'        => 'MULTI_VENDOR',
            'active_config_version' => 1,
            'status'                => 'ACTIVE',
            'updated_at'            => '2027-01-01 00:00:00',
        ]);
    }
}
