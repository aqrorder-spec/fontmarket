<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Contracts;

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
}
