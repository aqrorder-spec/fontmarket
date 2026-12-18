<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Queries;

use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadEvent;

/**
 * Delivery lifecycle stats read (STR-009): recent download_events rows
 * across entitlements — entitlement, asset version, timestamp, result +
 * risk metadata — for the admin/ops surface.
 *
 * ANY-scope by construction: the CALLER gates this read behind its own
 * permission check (Presentation boundary); this query deliberately
 * carries no authorization logic.
 *
 * @covers STR-009
 */
final class DeliveryStatsQuery
{
    public function __construct(
        private readonly DownloadEventRepositoryInterface $events,
    ) {
    }

    /**
     * @param int $limit bounded 1..200 (defensive clamp)
     *
     * @return list<array<string, mixed>>
     */
    public function recentEvents(int $limit = 50): array
    {
        $bounded = max(1, min(200, $limit));

        return array_map(
            static fn (DownloadEvent $event): array => $event->toArray(),
            $this->events->recent($bounded),
        );
    }
}
