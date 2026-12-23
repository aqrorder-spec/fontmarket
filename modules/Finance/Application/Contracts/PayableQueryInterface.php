<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Contracts;

use Modules\Finance\Application\DTO\PayoutAvailabilityBreakdown;

/**
 * Creator payable computation seam (FIN-004; invariant 10 basis): the
 * single authoritative "credits - debits" balance a payout request is
 * checked against.
 *
 * Payable = gross - fee - refunds - adjustments - previous payouts, per
 * currency, over the creator's ledger accounts.
 *
 * @covers FIN-004
 */
interface PayableQueryInterface
{
    /** Payable balance for (creatorId, currency) in minor units (>= 0). */
    public function payableForCreator(int $creatorId, string $currency): int;

    /**
     * F-05 (financial P0 wave): the payout availability breakdown —
     * ledger payable, ACTIVE payout reservations (requested|approved),
     * and the available-to-request amount, computed as one coherent
     * view. The ledger net alone must NEVER be labeled the immediately
     * available amount while active requests exist.
     */
    public function breakdownForCreator(int $creatorId, string $currency): PayoutAvailabilityBreakdown;
}
