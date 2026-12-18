<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Modules\Finance\Domain\Entities\LedgerEntry;

/**
 * Ledger entry repository (FIN-002/003). APPEND-ONLY: no update()/delete()
 * exists by design (invariant 9) — tests assert the absence. Aggregations
 * are single grouped SQL queries (N+1-free) over entries joined to accounts.
 *
 * @covers FIN-002 FIN-003
 */
interface LedgerEntryRepositoryInterface
{
    /**
     * Append entry lines for one transaction. Called from
     * LedgerTransactionRepositoryInterface::appendTransaction (database impl)
     * or directly by tests/fakes.
     *
     * @param list<LedgerEntry> $entries
     */
    public function insertMany(array $entries): void;

    /**
     * @return list<LedgerEntry>
     */
    public function listForTransaction(int $ledgerTransactionId): array;

    /**
     * Creator payable for one currency: SUM(credits) - SUM(debits) over the
     * creator's accounts (gross - fee - refunds - adjustments - payouts —
     * invariant 10 basis). Single aggregate query.
     */
    public function netMinorForCreator(int $creatorId, string $currency): int;

    /**
     * Per-currency category totals for one creator within a period
     * (statement generation, FIN-003). Single grouped query.
     *
     * @return list<array{currency: string, gross_minor: int, fee_minor: int, refund_minor: int, adjustment_minor: int, payout_minor: int}>
     */
    public function totalsForCreatorPeriod(int $creatorId, string $periodStart, string $periodEnd): array;

    /**
     * Platform-wide per-currency category totals within a period (admin
     * finance overview, FIN-003). Single grouped query.
     *
     * @return list<array{currency: string, gross_minor: int, fee_minor: int, refund_minor: int, adjustment_minor: int, payout_minor: int}>
     */
    public function totalsForPeriod(string $periodStart, string $periodEnd): array;
}
