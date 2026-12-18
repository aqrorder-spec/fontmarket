<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Queries;

use Modules\Finance\Application\Contracts\PayableQueryInterface;
use Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface;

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
    ) {
    }

    public function payableForCreator(int $creatorId, string $currency): int
    {
        return max(0, $this->entries->netMinorForCreator($creatorId, $currency));
    }
}
