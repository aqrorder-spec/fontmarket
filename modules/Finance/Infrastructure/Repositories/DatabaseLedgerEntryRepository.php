<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Time\Clock;
use Config\Database;
use Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;

/**
 * ledger_entries database repository (FIN-002/003). APPEND-ONLY: no
 * update()/delete() exists by design (invariant 9). The aggregations are
 * single grouped SQL queries (N+1-free) over entries joined to accounts;
 * creator-side totals only book creator-account rows, so the platform-side
 * mirror (gross/fee/creator_payable) never double-counts.
 *
 * @covers FIN-002 FIN-003
 */
final class DatabaseLedgerEntryRepository implements LedgerEntryRepositoryInterface
{
    private const COLUMNS = 'id, ledger_transaction_id, ledger_account_id, direction, category, amount_minor, currency, created_at';

    /** Category aggregation select (single grouped query). */
    private const CATEGORY_TOTALS_SELECT = <<<'SQL'
        e.currency AS currency,
        COALESCE(SUM(CASE WHEN e.category = 'gross_sales'   AND e.direction = 'credit' THEN e.amount_minor ELSE 0 END), 0) AS gross_minor,
        COALESCE(SUM(CASE WHEN e.category = 'platform_fee'  AND e.direction = 'debit'  THEN e.amount_minor ELSE 0 END), 0) AS fee_minor,
        COALESCE(SUM(CASE WHEN e.category = 'refund'        AND e.direction = 'debit'  THEN e.amount_minor ELSE 0 END), 0) AS refund_minor,
        COALESCE(SUM(CASE WHEN e.category = 'adjustment'    AND e.direction = 'debit'  THEN e.amount_minor ELSE 0 END), 0) AS adjustment_minor,
        COALESCE(SUM(CASE WHEN e.category = 'payout'        AND e.direction = 'debit'  THEN e.amount_minor ELSE 0 END), 0) AS payout_minor
        SQL;

    public function __construct(
        private readonly LedgerEntryModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insertMany(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $now  = $this->clock->nowString();
        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = [
                'ledger_transaction_id' => $entry->ledgerTransactionId,
                'ledger_account_id'    => $entry->ledgerAccountId,
                'direction'            => $entry->direction,
                'category'             => $entry->category,
                'amount_minor'         => $entry->amountMinor,
                'currency'             => $entry->currency,
                'created_at'           => $entry->createdAt?->format('Y-m-d H:i:s') ?? $now,
            ];
        }

        $this->model->builder()->insertBatch($rows);
    }

    public function listForTransaction(int $ledgerTransactionId): array
    {
        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('ledger_transaction_id', $ledgerTransactionId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): LedgerEntry => LedgerEntry::fromRow($row), $rows);
    }

    public function netMinorForCreator(int $creatorId, string $currency): int
    {
        $row = Database::connect()
            ->table('ledger_entries e')
            ->select("COALESCE(SUM(CASE WHEN e.direction = 'credit' THEN e.amount_minor ELSE -e.amount_minor END), 0) AS net_minor")
            ->join('ledger_accounts a', 'a.id = e.ledger_account_id')
            ->where('a.owner_type', 'creator')
            ->where('a.creator_id', $creatorId)
            ->where('a.currency', $currency)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? (int) ($row['net_minor'] ?? 0) : 0;
    }

    public function totalsForCreatorPeriod(int $creatorId, string $periodStart, string $periodEnd): array
    {
        return Database::connect()
            ->table('ledger_entries e')
            ->select(self::CATEGORY_TOTALS_SELECT)
            ->join('ledger_accounts a', 'a.id = e.ledger_account_id')
            ->where('a.owner_type', 'creator')
            ->where('a.creator_id', $creatorId)
            ->where('e.created_at >=', $periodStart)
            ->where('e.created_at <=', $periodEnd)
            ->groupBy('e.currency')
            ->orderBy('e.currency', 'ASC')
            ->get()
            ->getResultArray();
    }

    public function totalsForPeriod(string $periodStart, string $periodEnd): array
    {
        return Database::connect()
            ->table('ledger_entries e')
            ->select(self::CATEGORY_TOTALS_SELECT)
            ->join('ledger_accounts a', 'a.id = e.ledger_account_id')
            ->where('a.owner_type', 'creator')
            ->where('e.created_at >=', $periodStart)
            ->where('e.created_at <=', $periodEnd)
            ->groupBy('e.currency')
            ->orderBy('e.currency', 'ASC')
            ->get()
            ->getResultArray();
    }
}
