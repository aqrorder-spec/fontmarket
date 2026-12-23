<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Queries;

use Modules\Finance\Application\Contracts\PayableQueryInterface;
use Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Application\DTO\PayoutAvailabilityBreakdown;

/**
 * Payable computation (FIN-004; invariant 10): delegates to the single
 * aggregate repository query — credits minus debits over the creator's
 * ledger accounts for one currency
 * (= gross - fee - refunds - adjustments - previous payouts).
 *
 * @covers FIN-004
 */
final class PayableQuery implements PayableQueryInterface
{
    public function __construct(
        private readonly LedgerEntryRepositoryInterface $entries,
        private readonly ?PayoutRequestRepositoryInterface $payoutRequests = null,
    ) {
    }

    public function payableForCreator(int $creatorId, string $currency): int
    {
        return max(0, $this->entries->netMinorForCreator($creatorId, $currency));
    }

    /**
     * F-05 (financial P0 wave): the availability breakdown. NOTE: the
     * reservation read here is the UNLOCKED view — display/reporting
     * posture; the authoritative serialized read lives inside
     * RequestPayout's anchor-locked boundary.
     */
    public function breakdownForCreator(int $creatorId, string $currency): PayoutAvailabilityBreakdown
    {
        $payable  = $this->payableForCreator($creatorId, $currency);
        $reserved = $this->payoutRequests !== null
            ? $this->payoutRequests->activeReservedMinorFor($creatorId, $currency)
            : 0;

        return new PayoutAvailabilityBreakdown(
            $payable,
            $reserved,
            max(0, $payable - $reserved),
            $currency,
        );
    }
}
