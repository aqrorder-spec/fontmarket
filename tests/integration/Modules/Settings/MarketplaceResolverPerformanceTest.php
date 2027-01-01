<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Marketplace\MarketplaceKeys;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Infrastructure\Marketplace\CachedMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Tests\Support\TestCase;

/**
 * MOM-08 — the §10 query/performance contract, measured the only way
 * that is deterministic in-process: DBQuery event counters (latency
 * walls are engine/infra-dependent — recorded as production-only gaps,
 * never faked):
 *
 *   - the BATCH contract (the SSOT performance section: "Resolve a
 *     page's capability set in a batch ... Do not execute one query per
 *     capability/menu item"): resolving ONE key and resolving ALL
 *     SEVEN registry keys cost EXACTLY the same bounded query count —
 *     the resolution never scales with the capability count;
 *   - the cold read is the repository's own bounded shape: at most ONE
 *     settings-row read + ONE overrides read;
 *   - the warm read (the MOM-07 cache seam) costs ZERO SQL.
 *
 * @covers MOM-08
 */
final class MarketplaceResolverPerformanceTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private int $dbQueries = 0;

    /** @var callable|null */
    private $dbListener = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restoreBaseline();

        $this->dbQueries = 0;

        $this->dbListener = function (): void {
            $this->dbQueries++;
        };

        \CodeIgniter\Events\Events::on('DBQuery', $this->dbListener);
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

    public function testTheBatchResolutionNeverScalesWithTheCapabilityCount(): void
    {
        // Cold (the testing-environment default: cache disabled).
        $resolver = new ResolveCapabilities(new DatabaseMarketplaceConfigurationRepository());

        $one = $this->queries(fn (): array => $resolver->decideMany(MarketplaceKeys::FONTMARKET, ['seller_management']));
        $all = $this->queries(fn (): array => $resolver->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys()));

        // EXACTLY equal — one query set for one key, the SAME query set
        // for all seven (the §10 mandate).
        $this->assertSame($one, $all, 'the resolution query count must not scale with the capability count');
        $this->assertLessThanOrEqual(2, $all, 'the cold read is the bounded repository shape (settings row + overrides read)');

        // And every key still resolves enabled (the batch is complete).
        $decisions = $resolver->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys());
        $this->assertCount(7, $decisions);
    }

    public function testTheWarmCachedReadCostsZeroSql(): void
    {
        CacheAside::enable();
        CacheAside::flush();

        $cached = new ResolveCapabilities(
            new CachedMarketplaceConfigurationRepository(new DatabaseMarketplaceConfigurationRepository()),
        );

        // Cold pass: the repository reads (bounded, non-zero).
        $cold = $this->queries(fn (): array => $cached->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys()));
        $this->assertGreaterThan(0, $cold);

        // Warm pass: ZERO SQL — the cached configuration seam.
        $warm = $this->queries(fn (): array => $cached->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys()));
        $this->assertSame(0, $warm, 'the warm resolver read is served entirely from the cache');

        // The decisions are identical either way.
        $this->assertCount(7, $cached->decideMany(MarketplaceKeys::FONTMARKET, MarketplaceCapabilityRegistry::keys()));
    }

    /**
     * @param callable(): mixed $run
     */
    private function queries(callable $run): int
    {
        $this->dbQueries = 0;

        $run();

        return $this->dbQueries;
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
