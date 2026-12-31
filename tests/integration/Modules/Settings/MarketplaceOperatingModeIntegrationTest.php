<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Marketplace\CapabilityDecision;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Modules\Settings\Application\OperatingMode\GuardCapability;
use Modules\Settings\Application\OperatingMode\ProvideOperatingMode;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ConfigVersionConflict;
use Modules\Settings\Domain\OperatingMode\InvalidConfigurationDraft;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Domain\OperatingMode\MarketplaceConfigurationDraft;
use Modules\Settings\Domain\OperatingMode\UnknownCapability;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * MOM-01..03 spine over the real SQLite schema (the SSOT's TDD sequence):
 *
 *   - the MOM-02 migration seeded v1 is the INTERIM posture (MULTI_VENDOR,
 *     registry defaults, zero behavior change);
 *   - the resolver resolves every capability by mode default and fails
 *     closed on unknown keys;
 *   - the publisher validates the draft against the code-defined
 *     registry, persists the immutable version row, swaps the active
 *     pointer by CAS, and writes audit + outbox atomically;
 *   - overrides disable capabilities and close prerequisite chains;
 *   - a SINGLE_VENDOR posture (staged directly as a fixture — the real
 *     path is the MOM-05/06 transition state machine) disables every
 *     seller surface while refunds survive;
 *   - a stale expected_config_version conflicts with NO partial write.
 *
 * Every lane RESTORES the seeded baseline in tearDown: the marketplace
 * configuration is process-wide shared state and the suite's other
 * capability-gated flows must keep seeing the interim posture.
 *
 * @covers MOM-02 MOM-03
 */
final class MarketplaceOperatingModeIntegrationTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseMarketplaceConfigurationRepository $configurations;
    private ResolveCapabilities $resolver;
    private GuardCapability $guard;
    private ProvideOperatingMode $provider;
    private SpyOutbox $outbox;
    private SpyAuditWriter $audit;
    private PublishMarketplaceConfiguration $publisher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurations = new DatabaseMarketplaceConfigurationRepository();
        $this->resolver       = new ResolveCapabilities($this->configurations);
        $this->guard          = new GuardCapability($this->resolver);
        $this->provider       = new ProvideOperatingMode($this->configurations);

        $this->outbox    = new SpyOutbox();
        $this->audit     = new SpyAuditWriter();
        $this->publisher = new PublishMarketplaceConfiguration(
            $this->configurations,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );

        // The shared once-migration seeded v1; emptyTable is not enough
        // (a previous lane may have published later versions) — reseed the
        // deterministic baseline every lane.
        $this->restoreBaseline();
    }

    protected function tearDown(): void
    {
        $this->restoreBaseline();

        parent::tearDown();
    }

    public function testTheSeedIsTheInterimPosture(): void
    {
        $active = $this->configurations->findActive(MarketplaceKeys::FONTMARKET);

        $this->assertNotNull($active);
        $this->assertSame(1, $active->id);
        $this->assertSame('fontmarket', $active->marketplaceKey);
        $this->assertSame('GLOBAL', $active->scopeType);
        $this->assertSame('GLOBAL', $active->scopeKey);
        $this->assertSame(OperatingMode::MULTI_VENDOR, $active->operatingMode);
        $this->assertSame(1, $active->activeConfigVersion);
        $this->assertSame('ACTIVE', $active->status);
        $this->assertSame([], $active->overrides);

        // The seeded v1 version row — PUBLISHED, immutable.
        $version = db()->table('marketplace_setting_versions')
            ->where('marketplace_setting_id', 1)
            ->where('version_number', 1)
            ->get()->getRowArray();
        $this->assertNotNull($version);
        $this->assertSame('PUBLISHED', $version['status']);
        $this->assertSame('1.0', $version['registry_version']);
        $this->assertSame('MULTI_VENDOR', $version['operating_mode']);
        $payload = json_decode((string) $version['config_payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('MULTI_VENDOR', $payload['operating_mode']);
        $this->assertSame([], $payload['overrides']);
        $this->assertSame(['seller_management', 'seller_onboarding', 'seller_product_submission', 'seller_product_approval', 'commission_management', 'seller_payout', 'refund_management'], array_keys($payload['defaults']));

        $this->assertSame(OperatingMode::MULTI_VENDOR, $this->provider->current(MarketplaceKeys::FONTMARKET));
        $this->assertSame(1, $this->provider->currentVersion(MarketplaceKeys::FONTMARKET));
    }

    public function testAllSevenResolveByModeDefaultUnderTheSeed(): void
    {
        $decisions = $this->resolver->decideMany(
            MarketplaceKeys::FONTMARKET,
            MarketplaceCapabilityRegistry::keys(),
        );

        $this->assertSame(MarketplaceCapabilityRegistry::keys(), array_keys($decisions));

        foreach ($decisions as $key => $decision) {
            $this->assertTrue($decision->enabled, $key);
            $this->assertSame(CapabilityDecision::ENABLED_BY_MODE_DEFAULT, $decision->reason, $key);
            $this->assertSame(OperatingMode::MULTI_VENDOR, $decision->operatingMode, $key);
            $this->assertSame(1, $decision->configVersion, $key);
            $this->assertSame([], $decision->missingRequirements, $key);
        }

        // The guard passes every key under the seed.
        foreach (MarketplaceCapabilityRegistry::keys() as $key) {
            $this->guard->assertEnabled(MarketplaceKeys::FONTMARKET, $key);
        }

        $this->addToAssertionCount(1);
    }

    public function testUnknownKeyFailsClosed(): void
    {
        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'invented_key');

        $this->assertFalse($decision->enabled);
        $this->assertFalse($decision->isKnown());
        $this->assertSame(CapabilityDecision::UNKNOWN_CAPABILITY, $decision->reason);

        try {
            $this->guard->assertEnabled(MarketplaceKeys::FONTMARKET, 'invented_key');
            $this->fail('the guard must refuse an unregistered key');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_UNKNOWN, $refusal->errorCode);
            $this->assertFalse($refusal->decision->isKnown());
        }
    }

    public function testPublisherPublishesImmutableVersionAndSwapsPointer(): void
    {
        $draft = MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'MULTI_VENDOR',
            'overrides'      => [
                'seller_onboarding' => ['enabled' => false, 'reason' => 'MOM-03 lane: onboarding paused'],
            ],
        ]);

        $version = $this->publisher->handle($this->adminActor(), $draft, 1);

        $this->assertSame(2, $version);

        // (a) The immutable version row exists with the frozen snapshot.
        $row = db()->table('marketplace_setting_versions')
            ->where('marketplace_setting_id', 1)
            ->where('version_number', 2)
            ->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame('PUBLISHED', $row['status']);
        $payload = json_decode((string) $row['config_payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['seller_onboarding'], array_keys($payload['overrides']));
        $this->assertFalse($payload['overrides']['seller_onboarding']['enabled']);
        $this->assertSame('1.0', $payload['registry_version']);

        // (b) The active pointer moved to v2.
        $this->assertSame(2, db()->table('marketplace_settings')
            ->select('active_config_version')->where('id', 1)->get()->getRowArray()['active_config_version']);

        // (c) The current override row exists, stamped with v2.
        $override = db()->table('marketplace_capability_overrides')
            ->where('marketplace_setting_id', 1)->get()->getResultArray();
        $this->assertCount(1, $override);
        $this->assertSame('seller_onboarding', $override[0]['capability_key']);
        $this->assertSame('0', (string) $override[0]['enabled']);
        $this->assertSame('2', (string) $override[0]['config_version']);

        // (d) Audit + outbox joined the publication transaction.
        $this->assertSame(['settings.marketplace_configuration_published'], $this->audit->actions());
        $this->assertSame(['settings.marketplace_configuration_published'], $this->outbox->eventNames());

        // (e) The resolver + guard now refuse seller_onboarding.
        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_onboarding');
        $this->assertFalse($decision->enabled);
        $this->assertSame(CapabilityDecision::DISABLED_BY_CONFIGURATION, $decision->reason);
        $this->assertSame(2, $decision->configVersion);

        try {
            $this->guard->assertEnabled(MarketplaceKeys::FONTMARKET, 'seller_onboarding');
            $this->fail('seller_onboarding is off in v2');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $refusal->errorCode);
            $this->assertSame(CapabilityDecision::DISABLED_BY_CONFIGURATION, $refusal->decision->reason);
            $this->assertSame(2, $refusal->decision->configVersion);
        }
    }

    public function testPrerequisiteClosureDisablesDependents(): void
    {
        $draft = MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'MULTI_VENDOR',
            'overrides'      => [
                'commission_management' => ['enabled' => false, 'reason' => 'MOM-03 lane: commission rules frozen'],
            ],
        ]);

        $this->publisher->handle($this->adminActor(), $draft, 1);

        // seller_payout requires commission_management — the chain closes.
        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_payout');
        $this->assertFalse($decision->enabled);
        $this->assertSame(CapabilityDecision::DISABLED_MISSING_PREREQUISITE, $decision->reason);
        $this->assertSame(['commission_management'], $decision->missingRequirements);

        try {
            $this->guard->assertEnabled(MarketplaceKeys::FONTMARKET, 'seller_payout');
            $this->fail('seller_payout must refuse with the prerequisite code');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_PREREQUISITE_MISSING, $refusal->errorCode);
        }

        // seller_management itself stays on — only the dependent closed.
        $this->assertTrue($this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_management')->enabled);
    }

    public function testStaleExpectedVersionConflictsWithNoPartialWrite(): void
    {
        // A first publication moves the pointer to v2.
        $this->publisher->handle($this->adminActor(), MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'MULTI_VENDOR',
            'overrides'      => [
                'seller_payout' => ['enabled' => false, 'reason' => 'first'],
            ],
        ]), 1);

        $this->outbox->events = [];
        $this->audit->records = [];

        // The racing publisher still expects v1 — typed conflict, nothing written.
        try {
            $this->publisher->handle($this->adminActor(), MarketplaceConfigurationDraft::fromArray([
                'operating_mode' => 'MULTI_VENDOR',
                'overrides'      => [
                    'seller_management' => ['enabled' => false, 'reason' => 'stale'],
                ],
            ]), 1);
            $this->fail('a stale expected_config_version must conflict');
        } catch (ConfigVersionConflict $conflict) {
            $this->assertStringContainsString('stale expected_config_version 1 (active is v2)', $conflict->getMessage());
        }

        // No partial write: no v3, no seller_management override, pointer v2.
        $this->assertSame(0, db()->table('marketplace_setting_versions')
            ->where('version_number', 3)->countAllResults());
        $this->assertSame(0, db()->table('marketplace_capability_overrides')
            ->where('capability_key', 'seller_management')->countAllResults());
        $this->assertSame(2, db()->table('marketplace_settings')
            ->select('active_config_version')->where('id', 1)->get()->getRowArray()['active_config_version']);
        $this->assertSame([], $this->outbox->events);
        $this->assertSame([], $this->audit->records);
    }

    public function testModeChangeDraftRejected(): void
    {
        $draft = MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'SINGLE_VENDOR',
            'overrides'      => [],
        ]);

        $this->expectException(InvalidConfigurationDraft::class);
        $this->expectExceptionMessage('transition state machine');
        $this->publisher->handle($this->adminActor(), $draft, 1);
    }

    public function testUnregisteredOverrideKeyRejected(): void
    {
        $draft = MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'MULTI_VENDOR',
            'overrides'      => [
                'invented_key' => ['enabled' => false, 'reason' => 'no such capability'],
            ],
        ]);

        $this->expectException(UnknownCapability::class);
        $this->publisher->handle($this->adminActor(), $draft, 1);
    }

    public function testBlankOverrideReasonRejected(): void
    {
        $draft = MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'MULTI_VENDOR',
            'overrides'      => [
                'seller_payout' => ['enabled' => false, 'reason' => ''],
            ],
        ]);

        $this->expectException(InvalidConfigurationDraft::class);
        $this->expectExceptionMessage('non-empty approved reason');
        $this->publisher->handle($this->adminActor(), $draft, 1);
    }

    public function testEnablingAgainstTheModeRejectedUnderSingleVendorPosture(): void
    {
        // Fixture: a SINGLE_VENDOR posture staged directly (the real path is
        // the MOM-05/06 transition state machine — this lane tests the
        // resolution/validation SEMANTICS, not the transition).
        db()->table('marketplace_settings')->where('id', 1)->update(['operating_mode' => 'SINGLE_VENDOR']);

        $draft = MarketplaceConfigurationDraft::fromArray([
            'operating_mode' => 'SINGLE_VENDOR',
            'overrides'      => [
                'seller_management' => ['enabled' => true, 'reason' => 'trying to force it on'],
            ],
        ]);

        $this->expectException(InvalidConfigurationDraft::class);
        $this->expectExceptionMessage('against mode SINGLE_VENDOR');
        $this->publisher->handle($this->adminActor(), $draft, 1);
    }

    public function testSingleVendorPostureDisablesSellerSurfacesButKeepsRefunds(): void
    {
        db()->table('marketplace_settings')->where('id', 1)->update(['operating_mode' => 'SINGLE_VENDOR']);

        foreach (['seller_management', 'seller_onboarding', 'seller_product_submission', 'seller_product_approval', 'commission_management', 'seller_payout'] as $key) {
            $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, $key);
            $this->assertFalse($decision->enabled, $key);
            $this->assertSame(CapabilityDecision::DISABLED_BY_OPERATING_MODE, $decision->reason, $key);
        }

        // Refunds predate marketplace semantics — they survive the mode.
        $refund = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'refund_management');
        $this->assertTrue($refund->enabled);
        $this->assertSame(CapabilityDecision::ENABLED_BY_MODE_DEFAULT, $refund->reason);

        try {
            $this->guard->assertEnabled(MarketplaceKeys::FONTMARKET, 'seller_onboarding');
            $this->fail('seller onboarding must be off under SINGLE_VENDOR');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $refusal->errorCode);
        }
    }

    /**
     * An actor holding ADMIN_SETTINGS_MANAGE (the publisher's permission).
     */
    private function adminActor(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(1, ['admin'], [\Common\Authorization\Permissions::ADMIN_SETTINGS_MANAGE]);
    }

    /**
     * Deterministic baseline restoration (see class docblock): the
     * process-wide shared configuration must be the seeded interim
     * posture again after every lane.
     */
    private function restoreBaseline(): void
    {
        $now = '2027-01-01 00:00:00';

        db()->table('marketplace_capability_overrides')->emptyTable();
        db()->table('marketplace_setting_versions')->where('version_number >', 1)->delete();
        db()->table('marketplace_settings')->where('id', 1)->update([
            'operating_mode'        => 'MULTI_VENDOR',
            'active_config_version' => 1,
            'status'                => 'ACTIVE',
            'updated_at'            => $now,
        ]);
    }
}
