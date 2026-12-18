<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Finance\Domain\Contracts\CreatorStatementRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface;
use Modules\Finance\Domain\Entities\CreatorStatement;

/**
 * Generate creator statements (FIN-003).
 *
 * Aggregates the creator's ledger entries per currency within
 * [periodStart, periodEnd] — gross / fee / refund / adjustment / payout
 * totals from ONE grouped query (N+1-free) — and inserts one
 * creator_statements row per currency with payable computed at generation
 * (gross - fee - refund - adjustment, clamped at 0 for the unsigned column).
 *
 * Idempotent per (creator, period, currency) — the UNIQUE key backs
 * findByPeriod; re-runs return the existing row id instead of duplicating.
 * The FIRST currency's statement id is returned (multi-currency periods
 * generate one row each; the spark surface passes explicit dates).
 *
 * Manual surface: `php spark finance:generate-statement {creatorId}
 * {Y-m-d} {Y-m-d}`.
 *
 * @covers FIN-003
 */
final class GenerateCreatorStatement
{
    public function __construct(
        private readonly LedgerEntryRepositoryInterface $entries,
        private readonly CreatorStatementRepositoryInterface $statements,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int the statement id of the first currency bucket (0 when the
     *             creator had no ledger activity in the period)
     */
    public function handle(int $creatorId, DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd): int
    {
        $totals = $this->entries->totalsForCreatorPeriod(
            $creatorId,
            $periodStart->format('Y-m-d H:i:s'),
            $periodEnd->format('Y-m-d H:i:s'),
        );

        if ($totals === []) {
            return 0;
        }

        $generatedAt = $this->clock->now();
        $firstId     = 0;

        foreach ($totals as $row) {
            $currency = (string) $row['currency'];

            // Idempotency: the same (creator, period, currency) statement
            // already exists — return it instead of duplicating.
            $existing = $this->statements->findByPeriod($creatorId, $periodStart, $periodEnd, $currency);

            if ($existing !== null) {
                $firstId = $firstId === 0 ? $existing->id : $firstId;

                continue;
            }

            $statement = CreatorStatement::new(
                $creatorId,
                $periodStart,
                $periodEnd,
                $currency,
                (int) ($row['gross_minor'] ?? 0),
                (int) ($row['fee_minor'] ?? 0),
                (int) ($row['refund_minor'] ?? 0),
                (int) ($row['adjustment_minor'] ?? 0),
                $generatedAt,
            );

            $statementId = $this->statements->insert($statement);

            if ($firstId === 0) {
                $firstId = $statementId;
            }
        }

        return $firstId;
    }
}
