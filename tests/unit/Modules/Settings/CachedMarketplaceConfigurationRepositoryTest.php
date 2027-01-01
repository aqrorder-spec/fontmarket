<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Common\Cache\CacheAside;
use Modules\Settings\Infrastructure\Marketplace\CachedMarketplaceConfigurationRepository;
use Tests\Support\TestCase;

/**
 * The MOM-07 cached-repository kernel contract (the SSOT §10
 * version-aware caching over the repo's cache-aside generation scheme):
 * the second read is served from the cache (the inner repository is
 * consulted ONCE per generation), a namespace bump reloads, and a NULL
 * (missing configuration) is NEVER cached — the fail-closed path re-runs
 * the inner read every call.
 *
 * @covers \Modules\Settings\Infrastructure\Marketplace\CachedMarketplaceConfigurationRepository
 */
final class CachedMarketplaceConfigurationRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CacheAside::enable();
        CacheAside::flush();
    }

    protected function tearDown(): void
    {
        CacheAside::flush();
        CacheAside::disable();

        parent::tearDown();
    }

    public function testTheSecondReadIsServedFromTheCache(): void
    {
        $inner  = CountingRepository::withActive();
        $cached = new CachedMarketplaceConfigurationRepository($inner);

        $first  = $cached->findActive('fontmarket');
        $second = $cached->findActive('fontmarket');

        $this->assertSame(1, $inner->reads, 'the inner repository is consulted exactly once');
        $this->assertSame($first?->activeConfigVersion, $second?->activeConfigVersion);
        $this->assertSame($first?->operatingMode, $second?->operatingMode);
        $this->assertSame($first?->overrideFor('seller_onboarding')?->reason, $second?->overrideFor('seller_onboarding')?->reason);
        // The cache round-trip preserves the decision-relevant state.
        $this->assertTrue($second?->overrideFor('seller_onboarding') !== null);
    }

    public function testAGenerationBumpReloadsTheConfiguration(): void
    {
        $inner  = CountingRepository::withActive();
        $cached = new CachedMarketplaceConfigurationRepository($inner);

        $cached->findActive('fontmarket');
        $inner->bumpVersion(5); // a publication landed inside the inner state

        CacheAside::invalidate(\Common\Cache\CacheNamespaces::MARKETPLACE);

        $fresh = $cached->findActive('fontmarket');

        $this->assertSame(2, $inner->reads, 'the bump forces a fresh inner read');
        $this->assertSame(5, $fresh?->activeConfigVersion);
    }

    public function testAMissingConfigurationIsNeverCached(): void
    {
        $inner  = CountingRepository::withActive(null);
        $cached = new CachedMarketplaceConfigurationRepository($inner);

        $this->assertNull($cached->findActive('fontmarket'));
        $this->assertNull($cached->findActive('fontmarket'));
        $this->assertNull($cached->findActive('fontmarket'));

        // The fail-closed refusal re-runs the inner read EVERY call — a
        // stored null can never mask a configuration that landed later.
        $this->assertSame(3, $inner->reads);
    }
}

/** A counting double over the repository interface. */
final class CountingRepository implements \Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface
{
    public int $reads = 0;

    private ?\Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration $active;

    private function __construct(?callable $factory)
    {
        $this->active = $factory === null ? null : $factory();
    }

    public static function withActive(?int $version = 1): self
    {
        if ($version === null) {
            return new self(null);
        }

        return new self(static fn () => self::configuration($version));
    }

    public static function configuration(int $version): \Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration
    {
        return new \Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration(
            1,
            'fontmarket',
            'GLOBAL',
            'GLOBAL',
            \Common\Marketplace\OperatingMode::MULTI_VENDOR,
            $version,
            'ACTIVE',
            [
                'seller_onboarding' => new \Modules\Settings\Domain\OperatingMode\CapabilityOverride(
                    'seller_onboarding',
                    false,
                    'unit lane',
                    $version,
                ),
            ],
        );
    }

    public function bumpVersion(int $version): void
    {
        $this->active = self::configuration($version);
    }

    public function findActive(string $marketplaceKey): ?\Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration
    {
        ++$this->reads;

        return $this->active;
    }
}
