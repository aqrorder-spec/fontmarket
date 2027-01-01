<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Marketplace\CapabilityDecision;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Modules\Settings\Application\OperatingMode\ApproveModeTransition;
use Modules\Settings\Application\OperatingMode\ExecuteModeTransition;
use Modules\Settings\Application\OperatingMode\ProjectSellerNavigation;
use Modules\Settings\Application\OperatingMode\RequestModeTransition;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionPreflight;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * MOM-08 — the full dual-mode regression (the SSOT §13 FINAL step: "Run
 * both modes"): ONE lane drives the REAL transition machine through the
 * complete cycle — MULTI→SINGLE and back SINGLE→MULTI (the executor is
 * the only mode-change path; zero fixture mode-string writes) — and
 * asserts in SINGLE_VENDOR:
 *
 *   - every seller capability fails closed (the resolver's mode floor);
 *   - the capability GUARD refuses (the typed refusal);
 *   - the projected seller navigation is EMPTY for a creator actor;
 *   - the SHARED refund capability stays ENABLED (§2.1: shared domains
 *     exist in both modes);
 *   - the historical configuration rows stay readable and IMMUTABLE
 *     (the v1 snapshot untouched through the whole cycle);
 *
 * and after the return to MULTI_VENDOR: every seller surface green
 * again, both transition rows COMPLETED with the full event/audit
 * history, and NO open transition left behind.
 *
 * The §8.3 single→multi preflight prerequisite (an active commission
 * rule) is staged as FIXTURE data by the lane — the product surface
 * under regression is the dual-mode SEMANTICS.
 *
 * @covers MOM-08
 */
final class ModeTransitionDualModeRegressionTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private ResolveCapabilities $resolver;

    private ProjectSellerNavigation $navigation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restoreBaseline();

        $this->outbox    = new SpyOutbox();
        $this->audit     = new SpyAuditWriter();
        $this->resolver  = new ResolveCapabilities(new DatabaseMarketplaceConfigurationRepository());
        $this->navigation = new ProjectSellerNavigation($this->resolver);
    }

    protected function tearDown(): void
    {
        $this->restoreBaseline();

        parent::tearDown();
    }

    public function testTheFullCycleHoldsBothModesAndRestoresEverything(): void
    {
        // ----------------------------------------------------------
        // The regression precondition: under the seeded MULTI posture
        // every surface is green (the MOM-01..07 spine's own baseline).
        // ----------------------------------------------------------
        $multi = $this->resolver->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys());

        foreach ($multi as $key => $decision) {
            $this->assertTrue($decision->enabled, $key);
        }

        $this->assertCount(5, $this->navigation->sellerEntries($this->creator()));

        // ----------------------------------------------------------
        // Leg 1: MULTI -> SINGLE through the REAL machine.
        // ----------------------------------------------------------
        $machine = $this->machine();

        $toSingle = $machine['request']->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'MOM-08 leg 1');
        $machine['approve']->handle($this->admin(2), (int) $toSingle->id);
        $completedSingle = $machine['execute']->handle($this->admin(2), (int) $toSingle->id);

        $this->assertSame('COMPLETED', $completedSingle->status->value);
        $this->assertSame('SINGLE_VENDOR', db()->table('marketplace_settings')->select('operating_mode')->where('id', 1)->get()->getRowArray()['operating_mode']);

        // (a) Every seller capability fails closed under SINGLE.
        $single = $this->resolver->decideMany(
            MarketplaceKeys::FONTMARKET,
            ['seller_management', 'seller_onboarding', 'seller_product_submission', 'seller_product_approval', 'commission_management', 'seller_payout'],
        );

        foreach ($single as $key => $decision) {
            $this->assertFalse($decision->enabled, $key);
            $this->assertSame(CapabilityDecision::DISABLED_BY_OPERATING_MODE, $decision->reason, $key);
            $this->assertSame(OperatingMode::SINGLE_VENDOR, $decision->operatingMode, $key);
        }

        // (b) The guard refuses with the typed refusal.
        try {
            (new \Modules\Settings\Application\OperatingMode\GuardCapability($this->resolver))
                ->assertEnabled(MarketplaceKeys::FONTMARKET, 'seller_onboarding');
            $this->fail('seller_onboarding must refuse under SINGLE_VENDOR');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $refusal->errorCode);
            $this->assertSame(CapabilityDecision::DISABLED_BY_OPERATING_MODE, $refusal->decision->reason);
        }

        // (c) The projected seller navigation is empty.
        $this->assertSame([], $this->navigation->sellerEntries($this->creator()));

        // (d) The SHARED refund surface stays enabled (§2.1).
        $refund = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'refund_management');
        $this->assertTrue($refund->enabled, 'the shared refund domain exists in both modes');
        $this->assertSame(CapabilityDecision::ENABLED_BY_MODE_DEFAULT, $refund->reason);

        // (e) The historical rows stay readable + immutable: the seeded
        // v1 snapshot is untouched; two published version rows exist
        // (v1 seed + the transition's v2); nothing rewrote history.
        $v1 = db()->table('marketplace_setting_versions')
            ->where('marketplace_setting_id', 1)->where('version_number', 1)->get()->getRowArray();
        $this->assertNotNull($v1);
        $payload = json_decode((string) $v1['config_payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('MULTI_VENDOR', $payload['operating_mode']);
        $this->assertSame([], $payload['overrides']);

        $this->assertSame(
            2,
            db()->table('marketplace_setting_versions')->where('marketplace_setting_id', 1)->countAllResults(),
            'exactly the seed v1 + the transition v2 — history is append-only',
        );

        // ----------------------------------------------------------
        // Leg 2: SINGLE -> MULTI through the REAL machine. The §8.3
        // prerequisite (an active commission rule) is staged NOW —
        // BETWEEN the legs — because the rule is DIRECTIONAL on both
        // preflights: its presence is the single→multi prerequisite AND
        // the multi→single blocker (live revenue-share obligations); the
        // two legs would otherwise deadlock on one fixture.
        // ----------------------------------------------------------
        $this->stageActiveCommissionRule();

        $machine2 = $this->machine();

        $toMulti = $machine2['request']->handle($this->admin(3), OperatingMode::MULTI_VENDOR, 'MOM-08 leg 2');
        $this->assertSame('AWAITING_APPROVAL', $toMulti->status->value, 'the single→multi preflight passed on the staged commission rule');

        $machine2['approve']->handle($this->admin(4), (int) $toMulti->id);
        $completedMulti = $machine2['execute']->handle($this->admin(4), (int) $toMulti->id);

        $this->assertSame('COMPLETED', $completedMulti->status->value);
        $this->assertSame('MULTI_VENDOR', db()->table('marketplace_settings')->select('operating_mode')->where('id', 1)->get()->getRowArray()['operating_mode']);

        // ----------------------------------------------------------
        // Restored: every seller surface green again.
        // ----------------------------------------------------------
        $restored = $this->resolver->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys());

        foreach ($restored as $key => $decision) {
            $this->assertTrue($decision->enabled, $key);
            $this->assertSame(CapabilityDecision::ENABLED_BY_MODE_DEFAULT, $decision->reason, $key);
        }

        $this->assertCount(5, $this->navigation->sellerEntries($this->creator()));

        // The v1 snapshot STILL untouched; three version rows now (the
        // second transition's v3 appended — history append-only through
        // the whole cycle).
        $this->assertSame(
            3,
            db()->table('marketplace_setting_versions')->where('marketplace_setting_id', 1)->countAllResults(),
        );

        // No open transition left behind.
        $this->assertSame(
            0,
            db()->table('marketplace_mode_transitions')
                ->whereIn('status', ['PREFLIGHT', 'AWAITING_APPROVAL', 'APPROVED', 'EXECUTING'])
                ->countAllResults(),
        );

        // Both legs' event chains are on the record (the machine's own
        // outbox witnesses).
        $this->assertContains('settings.marketplace_operating_mode_changed', $this->outbox->eventNames());
        $this->assertContains('settings.marketplace_mode_transition_completed', $this->audit->actions());
    }

    /**
     * @return array{request: RequestModeTransition, approve: ApproveModeTransition, execute: ExecuteModeTransition}
     */
    private function machine(): array
    {
        $configurations = new DatabaseMarketplaceConfigurationRepository();
        $transitions    = new DatabaseModeTransitionRepository();
        $preflight      = new DatabaseModeTransitionPreflight();

        return [
            'request' => new RequestModeTransition($configurations, $transitions, $preflight, $this->outbox, $this->audit, new FixedClock()),
            'approve' => new ApproveModeTransition($transitions, $this->outbox, $this->audit, new FixedClock()),
            'execute' => new ExecuteModeTransition($configurations, $transitions, $preflight, $this->outbox, $this->audit, new FixedClock()),
        ];
    }

    private function stageActiveCommissionRule(): void
    {
        db()->table('commission_rules')->insert([
            'name'              => 'mom08-lane-rule',
            'rate_basis_points' => 1000,
            'currency'          => 'USD',
            'is_active'         => 1,
            'version'           => 1,
            'created_at'        => '2026-12-18 10:00:00',
            'updated_at'        => '2026-12-18 10:00:00',
        ]);
    }

    private function creator(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(21, ['creator'], [
            'creator.self.read',
            'finance.payouts.request',
            'catalog.products.view-own',
            'assets.upload',
        ]);
    }

    private function admin(int $id): \Common\Authorization\ActorContext
    {
        return $this->actorContext($id, ['admin'], ['*']);
    }

    private function restoreBaseline(): void
    {
        db()->table('marketplace_mode_transitions')->emptyTable();
        db()->table('marketplace_capability_overrides')->emptyTable();
        db()->table('marketplace_setting_versions')->where('version_number >', 1)->delete();
        db()->table('marketplace_settings')->where('id', 1)->update([
            'operating_mode'        => 'MULTI_VENDOR',
            'active_config_version' => 1,
            'status'                => 'ACTIVE',
            'updated_at'            => '2027-01-01 00:00:00',
        ]);
        db()->table('commission_rules')->where('name', 'mom08-lane-rule')->delete();
    }
}
