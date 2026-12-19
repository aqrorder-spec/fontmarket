<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\CommissionRuleRepositoryInterface;
use Modules\Finance\Domain\Entities\CommissionRule;
use Modules\Finance\Infrastructure\Models\CommissionRuleModel;

/**
 * commission_rules database repository (FIN-001). Rules are CONFIG, not
 * ledger rows: updates are allowed (version-bumped); the table ships EMPTY
 * per DEC-010, so activeRuleFor() returns null until an admin creates rules.
 *
 * activeRuleFor() resolves in PHP over the (small) active rows: exact
 * currency match beats any-currency (NULL) rows, newest version wins.
 *
 * @covers FIN-001
 */
final class DatabaseCommissionRuleRepository implements CommissionRuleRepositoryInterface
{
    private const COLUMNS = 'id, name, rate_basis_points, currency, is_active, version, created_at, updated_at';

    public function __construct(
        private readonly CommissionRuleModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function activeRuleFor(string $currency): ?CommissionRule
    {
        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('is_active', 1)
            ->groupStart()
                ->where('currency', $currency)
                ->orWhere('currency', null)
            ->groupEnd()
            ->orderBy('version', 'DESC')
            ->get()
            ->getResultArray();

        $best = null;

        foreach ($rows as $row) {
            // Currency-specific rows win over any-currency rows.
            if (($row['currency'] ?? null) === null && $best !== null) {
                continue;
            }

            $best = $row;

            if (($row['currency'] ?? null) === $currency) {
                break;
            }
        }

        return $best === null ? null : CommissionRule::fromRow($best);
    }

    public function list(int $limit = 100): array
    {
        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): CommissionRule => CommissionRule::fromRow($row), $rows);
    }

    public function insert(CommissionRule $rule): int
    {
        $now = $this->clock->nowString();

        $builder = $this->model->builder();
        $builder->insert([
            'name'              => $rule->name,
            'rate_basis_points' => $rule->rateBps,
            'currency'          => $rule->currency,
            'is_active'         => $rule->isActive ? 1 : 0,
            'version'           => $rule->version,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        return (int) $this->model->db->insertID();
    }

    public function update(CommissionRule $rule): void
    {
        $this->model->builder()
            ->where('id', $rule->id)
            ->update([
                'name'              => $rule->name,
                'rate_basis_points' => $rule->rateBps,
                'currency'          => $rule->currency,
                'is_active'         => $rule->isActive ? 1 : 0,
                'version'           => $rule->version,
                'updated_at'        => $this->clock->nowString(),
            ]);
    }
}
