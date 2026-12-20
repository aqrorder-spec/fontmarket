<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use Modules\Analytics\Config\AnalyticsRules;
use Tests\Support\TestCase;

/**
 * PRD §6.12 minimum-name coverage proof (ANA-001): every minimum
 * analytics name is reachable today through NAME_MAP (identity/rename
 * entries) or the passthrough policy (PASSTHROUGH_NAMES) — or is a
 * directly-recorded seam name (NOT_DERIVABLE, the wave-6 read-path
 * seam; all wired — MinimumEventCoverageTest proves the emission side).
 *
 * @covers ANA-001
 */
final class NameMapTest extends TestCase
{
    public function testEveryMinimumNameIsReachableOrADocumentedGap(): void
    {
        $mapped = array_values(AnalyticsRules::NAME_MAP);

        foreach (AnalyticsRules::PRD_MINIMUM_NAMES as $minimum) {
            $isMapped      = in_array($minimum, $mapped, true);
            $isPassthrough = in_array($minimum, AnalyticsRules::PASSTHROUGH_NAMES, true);
            $isGap         = in_array($minimum, AnalyticsRules::NOT_DERIVABLE, true);

            self::assertTrue(
                $isMapped || $isPassthrough || $isGap,
                sprintf(
                    'PRD §6.12 minimum name "%s" is neither mapped, passthrough nor a documented gap.',
                    $minimum,
                ),
            );
        }
    }

    public function testGapListIsExactlyTheDirectlyRecordedMinimumNames(): void
    {
        // Session-8 funnel batch: moderation.product_rejected became
        // domain-derived (ProductRejected → NAME_MAP rename) and left the
        // direct-record list; the four remaining names are wired at their
        // emitting read/edge paths (MinimumEventCoverageTest).
        self::assertSame(
            [
                'catalog.product_viewed',
                'catalog.specimen_interacted',
                'cart.item_added',
                'delivery.download_failed',
            ],
            AnalyticsRules::NOT_DERIVABLE,
        );
    }

    public function testGapsAreNotClaimedReachable(): void
    {
        $reachable = array_merge(
            array_values(AnalyticsRules::NAME_MAP),
            AnalyticsRules::PASSTHROUGH_NAMES,
        );

        foreach (AnalyticsRules::NOT_DERIVABLE as $gap) {
            self::assertNotContains($gap, $reachable);
        }
    }

    public function testEveryMinimumNameIsListedExactlyOnce(): void
    {
        self::assertCount(14, AnalyticsRules::PRD_MINIMUM_NAMES);
        self::assertCount(14, array_unique(AnalyticsRules::PRD_MINIMUM_NAMES));
    }

    public function testMappedNamesAreAllMinimumNames(): void
    {
        foreach (AnalyticsRules::NAME_MAP as $analyticsName) {
            self::assertContains($analyticsName, AnalyticsRules::PRD_MINIMUM_NAMES);
        }
    }

    public function testRenamedDomainEventsTranslateToPrdNames(): void
    {
        self::assertSame(
            'delivery.download_succeeded',
            AnalyticsRules::analyticsNameFor('delivery.download_completed'),
        );
        self::assertSame(
            'creator.product_submitted',
            AnalyticsRules::analyticsNameFor('catalog.product_submitted_for_review'),
        );
        self::assertSame(
            'moderation.product_approved',
            AnalyticsRules::analyticsNameFor('catalog.product_approved'),
        );
        self::assertSame(
            'moderation.product_rejected',
            AnalyticsRules::analyticsNameFor('catalog.product_rejected'),
        );
    }

    public function testUnknownDomainEventsPassThroughUnchanged(): void
    {
        self::assertSame('catalog.product_published', AnalyticsRules::analyticsNameFor('catalog.product_published'));
        self::assertSame('order.created', AnalyticsRules::analyticsNameFor('order.created'));
        self::assertSame('whatever.new_event', AnalyticsRules::analyticsNameFor('whatever.new_event'));
    }

    public function testSourceModuleIsPrefixDerivedWithDocumentedOverrides(): void
    {
        self::assertSame('Catalog', AnalyticsRules::sourceModuleFor('catalog.product_published'));
        self::assertSame('Payment', AnalyticsRules::sourceModuleFor('payment.succeeded'));
        self::assertSame('Search', AnalyticsRules::sourceModuleFor('catalog.search_performed'));
        self::assertSame('Payment', AnalyticsRules::sourceModuleFor('finance.refund_processed'));
        self::assertNull(AnalyticsRules::sourceModuleFor('unprefixed'));
    }
}
