<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Contracts;

use Modules\Delivery\Domain\Entities\DownloadEvent;

/**
 * Repository contract for the `download_events` table (STR-009): the
 * append-only lifecycle record — entitlement, asset version, timestamp,
 * result + risk metadata (buyer/correlation ids).
 *
 * Frozen surface: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers STR-009
 */
interface DownloadEventRepositoryInterface
{
    /** Append one lifecycle outcome row (safe inside an open transaction). */
    public function append(DownloadEvent $event): void;

    /**
     * Lifecycle history for one entitlement (newest first; bounded).
     *
     * @return list<DownloadEvent>
     */
    public function listForEntitlement(int $entitlementId, int $limit = 50): array;

    /**
     * Recent lifecycle rows across entitlements (newest first; bounded) —
     * the delivery stats read; any permission gating is the caller's.
     *
     * @return list<DownloadEvent>
     */
    public function recent(int $limit = 50): array;
}
