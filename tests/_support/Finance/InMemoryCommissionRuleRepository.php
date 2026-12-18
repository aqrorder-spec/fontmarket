<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Modules\Finance\Domain\Contracts\CommissionRuleRepositoryInterface;
use Modules\Finance\Domain\Entities\CommissionRule;

/**
 * In-memory commission rule fake (kept separate from the ledger fake —
 * PHP forbids one class implementing sibling repository interfaces whose
 * list()/insert() signatures collide). Ships EMPTY by default like the
 * DEC-010 production table.
 */
final class InMemoryCommissionRuleRepository implements CommissionRuleRepositoryInterface
{
    /** @var array<int, CommissionRule> */
    public array $rules = [];

    private int $sequence = 1;

    /** @param list<CommissionRule> $rules */
    public function __construct(array $rules = [])
    {
        foreach ($rules as $rule) {
            $this->insert($rule);
        }
    }

    public function activeRuleFor(string $currency): ?CommissionRule
    {
        $best = null;

        foreach ($this->rules as $rule) {
            if (! $rule->isActive) {
                continue;
            }

            if ($rule->currency !== null && $rule->currency !== $currency) {
                continue;
            }

            if ($best === null) {
                $best = $rule;

                continue;
            }

            // Currency-specific rows win over any-currency rows.
            if ($rule->currency === $currency && $best->currency === null) {
                $best = $rule;

                continue;
            }

            if ($rule->currency === $best->currency && $rule->version > $best->version) {
                $best = $rule;
            }
        }

        return $best;
    }

    public function list(int $limit = 100): array
    {
        return array_slice(array_values($this->rules), 0, max(1, $limit));
    }

    public function insert(CommissionRule $rule): int
    {
        $id = $this->sequence++;

        $this->rules[$id] = new CommissionRule(
            $id,
            $rule->name,
            $rule->rateBps,
            $rule->currency,
            $rule->isActive,
            $rule->version,
            $rule->createdAt,
            $rule->updatedAt,
        );

        return $id;
    }

    public function update(CommissionRule $rule): void
    {
        $this->rules[$rule->id] = $rule;
    }
}
