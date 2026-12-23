<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Modules\Asset\Application\DTO\DownloadDecision;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Modules\Delivery\Config\DeliveryRules;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Tests\Support\Delivery\FakeLicenseEntitlementQuery;
use Tests\Support\Delivery\FixedClock;
use Tests\Support\Delivery\InMemoryDownloadGrantRepository;
use Tests\Support\TestCase;

/**
 * STR-008/STR-009 authorization step over the frozen seam
 * (EntitlementAuthorizationQuery implements Asset's
 * EntitlementQueryInterface): no_entitlement denial, limit_reached
 * denial at the 24h window count, remaining budget under a capped
 * limit, and the uncapped default (TBD Marketplace.downloadAttemptLimit,
 * PRD §13.2).
 *
 * @covers STR-008 STR-009
 */
final class EntitlementAuthorizationQueryTest extends TestCase
{
    private const BUYER = 7;
    private const ENTITLEMENT = 5;
    private const ASSET_VERSION = 55;

    public function testNoEntitlementIsDeniedWithoutThrowing(): void
    {
        $query = new EntitlementAuthorizationQuery(
            new FakeLicenseEntitlementQuery([]),
            new InMemoryDownloadGrantRepository(),
            new FixedClock(),
            new \Tests\Support\Delivery\FixedDeliveryPolicy(),
        );

        $decision = $query->authorizeDownload(self::BUYER, self::ASSET_VERSION);

        self::assertFalse($decision->allowed);
        self::assertSame('no_entitlement', $decision->reason);
        self::assertNull($decision->entitlementId);
        self::assertNull($decision->grantsRemaining);
    }

    public function testLimitReachedDeniesWhenTheWindowCountHitsTheLimit(): void
    {
        $grants = new InMemoryDownloadGrantRepository();
        $grants->insert($this->issuedGrant('DG-one'));
        $grants->insert($this->issuedGrant('DG-two'));

        $query = new EntitlementAuthorizationQuery(
            $this->entitlements(),
            $grants,
            new FixedClock(),
            new \Tests\Support\Delivery\FixedDeliveryPolicy(2),
        );

        $decision = $query->authorizeDownload(self::BUYER, self::ASSET_VERSION);

        self::assertFalse($decision->allowed);
        self::assertSame('limit_reached', $decision->reason);
        self::assertNull($decision->entitlementId);
    }

    public function testCappedLimitGrantsWithRemainingBudget(): void
    {
        $grants = new InMemoryDownloadGrantRepository();
        $grants->insert($this->issuedGrant('DG-one'));

        $query = new EntitlementAuthorizationQuery(
            $this->entitlements(),
            $grants,
            new FixedClock(),
            new \Tests\Support\Delivery\FixedDeliveryPolicy(3),
        );

        $decision = $query->authorizeDownload(self::BUYER, self::ASSET_VERSION);

        self::assertTrue($decision->allowed);
        self::assertSame(self::ENTITLEMENT, $decision->entitlementId);
        self::assertSame(2, $decision->grantsRemaining);
        self::assertNull($decision->reason);
    }

    public function testUncappedDefaultGrantsWithNullRemaining(): void
    {
        $grants = new InMemoryDownloadGrantRepository();

        for ($i = 1; $i <= 5; $i++) {
            $grants->insert($this->issuedGrant(sprintf('DG-%d', $i)));
        }

        // Production default: DOWNLOAD_ATTEMPT_LIMIT = -1 (uncapped, TBD).
        $query = new EntitlementAuthorizationQuery(
            $this->entitlements(),
            $grants,
            new FixedClock(),
            new \Tests\Support\Delivery\FixedDeliveryPolicy(0),
        );

        $decision = $query->authorizeDownload(self::BUYER, self::ASSET_VERSION);

        self::assertInstanceOf(DownloadDecision::class, $decision);
        self::assertTrue($decision->allowed);
        self::assertSame(self::ENTITLEMENT, $decision->entitlementId);
        self::assertNull($decision->grantsRemaining, 'Uncapped policy leaves the budget uncounted.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function query(): EntitlementAuthorizationQuery
    {
        return new EntitlementAuthorizationQuery(
            $this->entitlements(),
            new InMemoryDownloadGrantRepository(),
            new FixedClock(),
            new \Tests\Support\Delivery\FixedDeliveryPolicy(),
        );
    }

    private function entitlements(): FakeLicenseEntitlementQuery
    {
        return new FakeLicenseEntitlementQuery([
            [
                'id'               => self::ENTITLEMENT,
                'buyer_id'         => self::BUYER,
                'status'           => 'active',
                'asset_version_id' => self::ASSET_VERSION,
                'order_number'     => 'FM-DeliveryUnit000000001',
                'price_minor'      => 1000,
            ],
        ]);
    }

    private function issuedGrant(string $grantRef): DownloadGrant
    {
        return DownloadGrant::issue(
            $grantRef,
            self::ENTITLEMENT,
            self::BUYER,
            self::ASSET_VERSION,
            'private/m/delivery-unit.otf',
            'proxied',
            null,
            '2026-12-18 10:05:00',
        );
    }
}
