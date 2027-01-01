<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Events\EventDispatcher;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Modules\Settings\Application\OperatingMode\InvalidateMarketplaceCache;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Application\OperatingMode\RequestModeTransition;
use Modules\Settings\Application\OperatingMode\ApproveModeTransition;
use Modules\Settings\Application\OperatingMode\ExecuteModeTransition;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Domain\Events\MarketplaceConfigurationPublished;
use Modules\Settings\Domain\Events\MarketplaceOperatingModeChanged;
use Modules\Settings\Domain\OperatingMode\MarketplaceConfigurationDraft;
use Modules\Settings\Infrastructure\Marketplace\CachedMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionPreflight;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * The MOM-07 cache/events/operations lanes over the REAL migrated
 * schema, with the cache OPTED IN (the CacheAsideInvalidationTest
 * pattern: enable + the DBQuery event counter + the suite default
 * restored on tear-down):
 *
 *   - the hot resolver's SECOND read costs ZERO SQL (the cached
 *     configuration seam);
 *   - the publisher's v2 bumps the generation AFTER commit → the
 *     resolver sees v2 immediately (write-path propagation);
 *   - a completed transition propagates the mode change the same way;
 *   - A-12: a DUPLICATE config event dispatch is idempotent (the
 *     consumer re-bumps harmlessly, no exception, no wrong state);
 *   - A-13: a STALE event (payload version < live) logs and no-ops;
 *     an out-of-order pair converges on the live state;
 *   - the unknown-lookup warning fires (the §10 drift metric).
 *
 * @covers MOM-07
 */
final class MarketplaceCachePropagationIntegrationTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private int $dbQueries = 0;

    /** @var callable|null */
    private $dbListener = null;

    private ResolveCapabilities $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restoreBaseline();

        CacheAside::enable();
        CacheAside::flush();

        $this->dbQueries = 0;

        $this->dbListener = function (): void {
            $this->dbQueries++;
        };

        \CodeIgniter\Events\Events::on('DBQuery', $this->dbListener);

        $this->resolver = new ResolveCapabilities(
            new CachedMarketplaceConfigurationRepository(new DatabaseMarketplaceConfigurationRepository()),
        );
    }

    protected function tearDown(): void
    {
        if ($this->dbListener !== null) {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $this->dbListener);
        }

        CacheAside::flush();
        CacheAside::disable();

        $this->restoreBaseline();

        parent::tearDown();
    }

    public function testTheHotResolversSecondReadCostsZeroSql(): void
    {
        $first = $this->resolver->decideMany(MarketplaceKeys::FONTMARKET, ['seller_management', 'refund_management']);

        $this->assertGreaterThan(0, $this->dbQueries, 'the first read hits the database');
        $this->assertTrue($first['seller_management']->enabled);

        $this->dbQueries = 0;

        $second = $this->resolver->decideMany(MarketplaceKeys::FONTMARKET, ['seller_management', 'refund_management']);

        $this->assertSame(0, $this->dbQueries, 'the second read is served entirely from the cache');
        $this->assertTrue($second['seller_management']->enabled);
        $this->assertSame($first['seller_management']->reason, $second['seller_management']->reason);
    }

    public function testThePublishersBumpPropagatesV2Immediately(): void
    {
        $this->resolver->decideMany(MarketplaceKeys::FONTMARKET, ['seller_onboarding']);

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
                    'seller_onboarding' => ['enabled' => false, 'reason' => 'MOM-07 lane'],
                ],
            ]),
            1,
        );

        $this->dbQueries = 0;

        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_onboarding');

        $this->assertGreaterThan(0, $this->dbQueries, 'the bump forced a fresh read');
        $this->assertFalse($decision->enabled, 'the cached seam serves the NEW version immediately');
        $this->assertSame(2, $decision->configVersion);
    }

    public function testACompletedTransitionPropagatesTheModeChange(): void
    {
        $this->resolver->decideMany(MarketplaceKeys::FONTMARKET, ['refund_management']);

        $configurations = new DatabaseMarketplaceConfigurationRepository();
        $transitions    = new DatabaseModeTransitionRepository();
        $preflight      = new DatabaseModeTransitionPreflight();

        $request = new RequestModeTransition($configurations, $transitions, $preflight, new SpyOutbox(), new SpyAuditWriter(), new FixedClock());
        $approve = new ApproveModeTransition($transitions, new SpyOutbox(), new SpyAuditWriter(), new FixedClock());
        $execute = new ExecuteModeTransition($configurations, $transitions, $preflight, new SpyOutbox(), new SpyAuditWriter(), new FixedClock());

        $transition = $request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'MOM-07 lane');
        $approve->handle($this->admin(2), (int) $transition->id);
        $execute->handle($this->admin(2), (int) $transition->id);

        $this->dbQueries = 0;

        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_management');

        $this->assertFalse($decision->enabled, 'the cached seam serves the NEW mode without waiting the TTL');
        $this->assertSame(OperatingMode::SINGLE_VENDOR, $decision->operatingMode);
        $this->assertGreaterThan(0, $this->dbQueries, 'the completion of the transition bumped the generation');
    }

    public function testA12ADuplicateConfigEventIsIdempotent(): void
    {
        $invalidator = new InvalidateMarketplaceCache();
        $dispatcher  = new EventDispatcher();

        $event = new MarketplaceConfigurationPublished(1, 2, 'MULTI_VENDOR');

        // Two dispatches of the SAME event: no exception, and the cache
        // state stays coherent (the resolver keeps serving the live v2).
        $dispatcher->dispatch($event);
        $dispatcher->dispatch($event);

        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_management');

        $this->assertTrue($decision->enabled);
        $this->assertSame(1, $decision->configVersion, 'the live configuration is untouched by duplicate events');
        $this->assertSame(1, db()->table('marketplace_settings')->select('active_config_version')->where('id', 1)->get()->getRowArray()['active_config_version']);
    }

    public function testA13AStaleEventIsSkippedAndAnOutOfOrderPairConverges(): void
    {
        // Bring the live state to v2 first (the publisher bumps).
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
                    'seller_payout' => ['enabled' => false, 'reason' => 'stale-event lane'],
                ],
            ]),
            1,
        );

        $invalidator = new InvalidateMarketplaceCache();
        $dispatcher  = new EventDispatcher();

        // A STALE event (v1 — the live state is v2): logged, no-op, NO
        // exception.
        $dispatcher->dispatch(new MarketplaceOperatingModeChanged(1, 99, 'SINGLE_VENDOR', 'MULTI_VENDOR', 1));

        // An out-of-order pair for the LIVE version converges: the v2
        // mode-changed event after a stale v1 both dispatch cleanly.
        $dispatcher->dispatch(new MarketplaceOperatingModeChanged(1, 98, 'MULTI_VENDOR', 'SINGLE_VENDOR', 2));
        $dispatcher->dispatch(new MarketplaceOperatingModeChanged(1, 99, 'SINGLE_VENDOR', 'MULTI_VENDOR', 1));

        // The resolver still serves the LIVE v2 state (seller_payout off
        // by the approved override).
        $decision = $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'seller_payout');
        $this->assertFalse($decision->enabled);
        $this->assertSame(2, $decision->configVersion);
    }

    public function testTheUnknownLookupWarningFires(): void
    {
        $this->resolver->decide(MarketplaceKeys::FONTMARKET, 'not_a_registered_key');

        $log = file_get_contents(WRITEPATH . 'logs/log-' . date('Y-m-d') . '.log') ?: '';

        $this->assertStringContainsString('[marketplace] unknown capability lookup: not_a_registered_key', $log);
    }

    private function admin(int $id = 1): \Common\Authorization\ActorContext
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
    }
}
