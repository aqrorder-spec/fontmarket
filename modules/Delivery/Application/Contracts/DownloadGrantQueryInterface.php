<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Contracts;

/**
 * Buyer-scoped grant history read (STR-008 presentation surface; PRD §8.3:
 * reads across layers go through explicit Query Contracts).
 *
 * Buyer-scoped by construction: only the requesting buyer's own grants
 * for one entitlement ever surface (unknown/not-owned ids render empty —
 * IDOR-safe, License EntitlementQuery posture).
 *
 * @covers STR-008
 */
interface DownloadGrantQueryInterface
{
    /**
     * The buyer's grant rows for one entitlement (newest first;
     * ViewModel-safe rows — no object key, no URL).
     *
     * @return list<array<string, mixed>>
     */
    public function grantsForBuyer(int $buyerId, int $entitlementId): array;
}
