<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Modules\Delivery\Config\DeliveryRules;
use Modules\Delivery\Infrastructure\SettingsBackedDeliveryPolicy;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Tests\Support\TestCase;

/**
 * SET-001 (wave 4): the settings-backed delivery policy — the persisted
 * Marketplace.downloadAttemptLimit / Marketplace.downloadUrlTtlSeconds
 * become ENFORCED live policy (read per evaluation; the catalog's
 * write-side bounds are authoritative, the read side clamps
 * defensively; a settings outage degrades to the DeliveryRules
 * constants, never a hard download-path failure).
 *
 * @covers SET-001 (PRD §13.2 dynamic settings enforcement)
 */
final class SettingsBackedDeliveryPolicyTest extends TestCase
{
    public function testThePersistedAttemptLimitBecomesTheLiveLimit(): void
    {
        $policy = new SettingsBackedDeliveryPolicy(StubSettingsService::withValues(5, 90));

        self::assertSame(5, $policy->downloadAttemptLimit());
    }

    public function testZeroIsUncappedPerCatalogSemantics(): void
    {
        $policy = new SettingsBackedDeliveryPolicy(StubSettingsService::withValues(0, 300));

        self::assertSame(0, $policy->downloadAttemptLimit());
    }

    public function testThePersistedTtlBecomesTheLiveTtlWithinCatalogBounds(): void
    {
        $policy = new SettingsBackedDeliveryPolicy(StubSettingsService::withValues(0, 90));

        self::assertSame(90, $policy->downloadUrlTtlSeconds());
    }

    public function testTtlReadsClampToTheCatalogBoundsDefensively(): void
    {
        $tooSmall = new SettingsBackedDeliveryPolicy(StubSettingsService::withValues(0, 1));
        $tooLarge = new SettingsBackedDeliveryPolicy(StubSettingsService::withValues(0, 99999));

        self::assertSame(30, $tooSmall->downloadUrlTtlSeconds());
        self::assertSame(3600, $tooLarge->downloadUrlTtlSeconds());
    }

    public function testASettingsOutageDegradesToTheDocumentedDefaults(): void
    {
        $policy = new SettingsBackedDeliveryPolicy(null);

        // The production resolution path answers through the module
        // service (ArraySettingStore defaults in the test lane):
        // downloadAttemptLimit default 0 (uncapped) and TTL default 300 —
        // i.e. exactly the documented DeliveryRules posture.
        self::assertSame(DeliveryRules::DOWNLOAD_TTL_SECONDS, $policy->downloadUrlTtlSeconds());
        self::assertSame(0, $policy->downloadAttemptLimit());
    }
}

/**
 * Minimal typed double — only the two policy-relevant accessors carry
 * meaning; the rest are inert stubs.
 */
final class StubSettingsService implements SettingsServiceInterface
{
    private function __construct(
        private readonly int $attemptLimit,
        private readonly int $ttlSeconds,
    ) {
    }

    public static function withValues(int $attemptLimit, int $ttlSeconds): self
    {
        return new self($attemptLimit, $ttlSeconds);
    }

    public function siteName(): string
    {
        return 'FontMarket';
    }

    public function platformFeePercent(): ?float
    {
        return null;
    }

    public function downloadAttemptLimit(): int
    {
        return $this->attemptLimit;
    }

    public function downloadUrlTtlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    public function activePaymentProviders(): array
    {
        return ['fake'];
    }

    public function maintenanceMode(): bool
    {
        return false;
    }

    public function defaultCurrency(): string
    {
        return 'USD';
    }

    public function update(\Common\Authorization\ActorContext $actor, string $key, mixed $value, string $reason): void
    {
        // Inert: the policy lane never writes.
    }

    public function typedCurrent(string $key): mixed
    {
        return null;
    }
}
