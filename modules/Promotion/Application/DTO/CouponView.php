<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\DTO;

/**
 * Admin-facing coupon row view (MKT admin surface: list, edit form,
 * redemption counters).
 *
 * @covers MKT-001
 */
final class CouponView
{
    /**
     * @param int             $id
     * @param string          $code
     * @param string          $discountType    'percentage'|'fixed'
     * @param int             $discountValue   points or minor units
     * @param int|null        $usageLimitGlobal
     * @param int|null        $usageLimitPerUser
     * @param int|null        $minCartAmountMinor
     * @param list<int>|null  $eligibleTemplateIds
     * @param string|null     $startsAt
     * @param string|null     $endsAt
     * @param bool            $isActive
     * @param string|null     $createdAt
     * @param int             $redemptionCount live global redemption count
     */
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $discountType,
        public readonly int $discountValue,
        public readonly ?int $usageLimitGlobal,
        public readonly ?int $usageLimitPerUser,
        public readonly ?int $minCartAmountMinor,
        public readonly ?array $eligibleTemplateIds,
        public readonly ?string $startsAt,
        public readonly ?string $endsAt,
        public readonly bool $isActive,
        public readonly ?string $createdAt,
        public readonly int $redemptionCount,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, int $redemptionCount): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            code: (string) ($row['code'] ?? ''),
            discountType: (string) ($row['discount_type'] ?? 'percentage'),
            discountValue: (int) ($row['discount_value'] ?? 0),
            usageLimitGlobal: isset($row['usage_limit_global']) && $row['usage_limit_global'] !== null
                ? (int) $row['usage_limit_global'] : null,
            usageLimitPerUser: isset($row['usage_limit_per_user']) && $row['usage_limit_per_user'] !== null
                ? (int) $row['usage_limit_per_user'] : null,
            minCartAmountMinor: isset($row['min_cart_amount_minor']) && $row['min_cart_amount_minor'] !== null
                ? (int) $row['min_cart_amount_minor'] : null,
            eligibleTemplateIds: is_array($row['eligible_template_ids'] ?? null)
                ? array_map(static fn ($id): int => (int) $id, $row['eligible_template_ids'])
                : null,
            startsAt: $row['starts_at'] ?? null,
            endsAt: $row['ends_at'] ?? null,
            isActive: (bool) ($row['is_active'] ?? false),
            createdAt: $row['created_at'] ?? null,
            redemptionCount: $redemptionCount,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                   => $this->id,
            'code'                 => $this->code,
            'discount_type'        => $this->discountType,
            'discount_value'       => $this->discountValue,
            'usage_limit_global'   => $this->usageLimitGlobal,
            'usage_limit_per_user' => $this->usageLimitPerUser,
            'min_cart_amount_minor' => $this->minCartAmountMinor,
            'eligible_template_ids' => $this->eligibleTemplateIds,
            'starts_at'            => $this->startsAt,
            'ends_at'              => $this->endsAt,
            'is_active'            => $this->isActive,
            'created_at'           => $this->createdAt,
            'redemption_count'     => $this->redemptionCount,
        ];
    }
}
