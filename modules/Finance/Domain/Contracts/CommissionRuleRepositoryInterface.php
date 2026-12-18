<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Modules\Finance\Domain\Entities\CommissionRule;

/**
 * Commission rule repository (FIN-001). Rules are CONFIG, not ledger rows:
 * updates are allowed (version-bumped); per-transaction history is preserved
 * by the commission_config_snapshot column on ledger_transactions.
 *
 * Ships EMPTY (DEC-010): no seed inserts — activeRuleFor() returns null and
 * RecordOrderSettlement snapshots the DEFAULT_COMMISSION_BPS fallback.
 *
 * @covers FIN-001
 */
interface CommissionRuleRepositoryInterface
{
    /**
     * Active rule for a currency: currency-specific rows win over
     * any-currency (NULL) rows; newest version wins; null when none.
     */
    public function activeRuleFor(string $currency): ?CommissionRule;

    /**
     * @return list<CommissionRule>
     */
    public function list(int $limit = 100): array;

    /** Persist a new rule; returns the id. */
    public function insert(CommissionRule $rule): int;

    /** Persist an updated rule (version already bumped by the caller). */
    public function update(CommissionRule $rule): void;
}
