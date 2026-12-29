<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Entities;

use InvalidArgumentException;
use Modules\Promotion\Config\PromotionRules;
use Modules\Promotion\Domain\Enums\DiscountType;

/**
 * Coupon aggregate root (PRD §6.10 MKT; `coupons` row).
 *
 * Shape invariants live here (validated once on construction from any
 * row — inserts and hydration alike): a percentage carries 1..100 whole
 * points, a fixed discount a positive minor amount, the code is
 * normalized uppercase within its grammar, and the validity window is
 * start <= end. USE-LIMIT validation needs live redemption counts and
 * therefore lives in the EvaluateCoupon use case (server-side, PRD §6.10).
 *
 * Money discipline (ADR-0010): every amount is integer minor units; the
 * percentage computation uses integer floor division — no float anywhere.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers MKT-001 MKT-002 MKT-003
 */
final class Coupon
{
    /**
     * F-03 (financial P0 wave): the coupon's funding source —
     * 'platform' is the ONLY supported policy (ADR-0019, ACCEPTED
     * 2026-12-21: the platform absorbs the discount; per-item creator
     * payables are untouched and the Finance settlement books the
     * subsidy as an explicit promotion_expense leg). Any other value on
     * a coupon row is REJECTED at evaluation time — never silently
     * treated as another policy.
     */
    public const FUNDING_SOURCE_PLATFORM = 'platform';
    /**
     * @param int               $id                       row id (null pre-insert)
     * @param string            $code                     normalized uppercase code (UNIQUE)
     * @param DiscountType      $discountType             percentage | fixed
     * @param int               $discountValue            percent points (1..100) or minor units
     * @param int|null          $usageLimitGlobal         total redemptions allowed (null = unlimited)
     * @param int|null          $usageLimitPerUser        per-buyer redemptions allowed (null = unlimited)
     * @param int|null          $minCartAmountMinor       order-subtotal floor (null = none)
     * @param list<int>|null    $eligibleTemplateIds      eligible license template ids (null = all)
     * @param string|null       $startsAt                 'Y-m-d H:i:s' window start (null = open)
     * @param string|null       $endsAt                   'Y-m-d H:i:s' window end (null = open)
     * @param bool              $isActive                 admin deactivation switch (soft refusal)
     * @param string|null       $createdAt
     * @param string|null       $updatedAt
     */
    private function __construct(
        public readonly ?int $id,
        public readonly string $code,
        public readonly DiscountType $discountType,
        public readonly int $discountValue,
        public readonly ?int $usageLimitGlobal,
        public readonly ?int $usageLimitPerUser,
        public readonly ?int $minCartAmountMinor,
        public readonly ?array $eligibleTemplateIds,
        public readonly ?string $startsAt,
        public readonly ?string $endsAt,
        public readonly bool $isActive,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($code === '' || strlen($code) > PromotionRules::CODE_MAX_LENGTH
            || preg_match(PromotionRules::CODE_PATTERN, $code) !== 1) {
            throw new InvalidArgumentException('Coupon code shape invalid (uppercase letters, digits, dashes).');
        }

        if ($discountType === DiscountType::PERCENTAGE
            && ($discountValue < PromotionRules::PERCENTAGE_MIN || $discountValue > PromotionRules::PERCENTAGE_MAX)) {
            throw new InvalidArgumentException('Percentage discount must be whole points between 1 and 100.');
        }

        if ($discountType === DiscountType::FIXED
            && ($discountValue <= 0 || $discountValue > PromotionRules::FIXED_VALUE_MAX)) {
            throw new InvalidArgumentException('Fixed discount must be positive minor units within the sane bound.');
        }

        foreach ([$usageLimitGlobal, $usageLimitPerUser, $minCartAmountMinor] as $nullableInt) {
            if ($nullableInt !== null && $nullableInt < 1) {
                throw new InvalidArgumentException('Usage limits and the minimum cart amount must be positive when set.');
            }
        }

        if ($startsAt !== null && $endsAt !== null && $endsAt < $startsAt) {
            throw new InvalidArgumentException('Coupon window must start before it ends.');
        }
    }

    /**
     * Repository hydration seam (::fromRow, CONVENTIONS.md DTO naming).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            code: strtoupper((string) ($row['code'] ?? '')),
            discountType: DiscountType::from((string) ($row['discount_type'] ?? DiscountType::PERCENTAGE->value)),
            discountValue: (int) ($row['discount_value'] ?? 0),
            usageLimitGlobal: isset($row['usage_limit_global']) && $row['usage_limit_global'] !== null
                ? (int) $row['usage_limit_global'] : null,
            usageLimitPerUser: isset($row['usage_limit_per_user']) && $row['usage_limit_per_user'] !== null
                ? (int) $row['usage_limit_per_user'] : null,
            minCartAmountMinor: isset($row['min_cart_amount_minor']) && $row['min_cart_amount_minor'] !== null
                ? (int) $row['min_cart_amount_minor'] : null,
            eligibleTemplateIds: self::decodeTemplates($row['eligible_license_templates'] ?? null),
            startsAt: $row['starts_at'] ?? null,
            endsAt: $row['ends_at'] ?? null,
            isActive: (bool) ($row['is_active'] ?? false),
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * Admin authoring path: normalize the typed code once, validate shape.
     */
    public static function draft(
        string $code,
        DiscountType $discountType,
        int $discountValue,
        ?int $usageLimitGlobal,
        ?int $usageLimitPerUser,
        ?int $minCartAmountMinor,
        ?array $eligibleTemplateIds,
        ?string $startsAt,
        ?string $endsAt,
        bool $isActive = true,
    ): self {
        return new self(
            id: null,
            code: strtoupper(trim($code)),
            discountType: $discountType,
            discountValue: $discountValue,
            usageLimitGlobal: $usageLimitGlobal,
            usageLimitPerUser: $usageLimitPerUser,
            minCartAmountMinor: $minCartAmountMinor,
            eligibleTemplateIds: $eligibleTemplateIds,
            startsAt: $startsAt !== '' ? $startsAt : null,
            endsAt: $endsAt !== '' ? $endsAt : null,
            isActive: $isActive,
            createdAt: null,
            updatedAt: null,
        );
    }

    /**
     * CI4 4.7 DataConverter seam (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Discount share for a given subtotal (MKT-001) — integer minor
     * units only: percentage = floor(subtotal * value / 100); fixed is
     * capped at the subtotal so the order total can never go negative.
     */
    public function discountFor(int $subtotalMinor): int
    {
        if ($subtotalMinor <= 0) {
            return 0;
        }

        if ($this->discountType === DiscountType::PERCENTAGE) {
            return intdiv($subtotalMinor * $this->discountValue, 100);
        }

        return min($this->discountValue, $subtotalMinor);
    }

    /**
     * Window check against a 'Y-m-d H:i:s' now string (MKT-002):
     * inclusive bounds; open ends are unbounded.
     */
    public function withinWindow(string $nowSql): bool
    {
        if ($this->startsAt !== null && $nowSql < $this->startsAt) {
            return false;
        }

        if ($this->endsAt !== null && $nowSql > $this->endsAt) {
            return false;
        }

        return true;
    }

    /**
     * Eligible-license gate (MKT-003): true when the coupon carries no
     * restriction, or when at least one cart license template id is on
     * the eligible list.
     *
     * @param list<int> $cartTemplateIds
     */
    public function eligibleForCart(array $cartTemplateIds): bool
    {
        if ($this->eligibleTemplateIds === null || $this->eligibleTemplateIds === []) {
            return true;
        }

        foreach ($cartTemplateIds as $templateId) {
            if (in_array((int) $templateId, $this->eligibleTemplateIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Immutable order snapshot (PRD §6.10: every promo must be stored in
     * the order snapshot) — the full rule set at redemption time.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'coupon_id'     => $this->id,
            'code'          => $this->code,
            // F-03: the funding policy rides the immutable snapshot —
            // settlement/refund read it from the ORDER row, never from
            // mutable coupon configuration.
            'funding_source' => self::FUNDING_SOURCE_PLATFORM,
            'discount_type' => $this->discountType->value,
            'discount_value' => $this->discountValue,
            'usage_limit_global' => $this->usageLimitGlobal,
            'usage_limit_per_user' => $this->usageLimitPerUser,
            'min_cart_amount_minor' => $this->minCartAmountMinor,
            'eligible_template_ids' => $this->eligibleTemplateIds,
            'starts_at'     => $this->startsAt,
            'ends_at'       => $this->endsAt,
        ];
    }

    /**
     * Insert row for the persistence layer (CONVENTIONS.md: the entity
     * owns its column mapping; eligible template ids are JSON-encoded
     * here exactly once).
     *
     * @return array<string, mixed>
     */
    public function toInsertRow(): array
    {
        return [
            'code'                    => $this->code,
            'discount_type'           => $this->discountType->value,
            'discount_value'          => $this->discountValue,
            'usage_limit_global'      => $this->usageLimitGlobal,
            'usage_limit_per_user'    => $this->usageLimitPerUser,
            'min_cart_amount_minor'   => $this->minCartAmountMinor,
            'eligible_license_templates' => $this->eligibleTemplateIds === null
                ? null
                : json_encode($this->eligibleTemplateIds, JSON_THROW_ON_ERROR),
            'starts_at'               => $this->startsAt,
            'ends_at'                 => $this->endsAt,
            'is_active'               => $this->isActive,
        ];
    }

    /**
     * Rules-update row (admin edit path; activation is separate).
     *
     * PM5-REM-02 (PM-AUD-05 PM5-PRO-03c): the NINE rule columns only —
     * `is_active` NEVER rides this row (the flag belongs to the separate
     * SetCouponActive command alone; before the fix this returned the
     * full insert row, so a rules edit racing a lifecycle toggle
     * re-wrote the activation flag from a STALE read).
     *
     * @return array<string, mixed>
     */
    public function toRulesUpdateRow(): array
    {
        $row = $this->toInsertRow();
        unset($row['is_active']);

        return $row;
    }

    /**
     * Immutable activation switch (admin lifecycle; the coupon rules stay
     * otherwise identical).
     */
    public function withActive(bool $isActive): self
    {
        return new self(
            $this->id,
            $this->code,
            $this->discountType,
            $this->discountValue,
            $this->usageLimitGlobal,
            $this->usageLimitPerUser,
            $this->minCartAmountMinor,
            $this->eligibleTemplateIds,
            $this->startsAt,
            $this->endsAt,
            $isActive,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Drafted rules re-attached to a persisted row id (the update
     * command targets the row; Coupon is immutable-by-construction).
     */
    public function withId(int $id): self
    {
        return new self(
            $id,
            $this->code,
            $this->discountType,
            $this->discountValue,
            $this->usageLimitGlobal,
            $this->usageLimitPerUser,
            $this->minCartAmountMinor,
            $this->eligibleTemplateIds,
            $this->startsAt,
            $this->endsAt,
            $this->isActive,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * @param list<int>|null $templates
     * @return list<int>|null
     */
    private static function decodeTemplates(mixed $templates): ?array
    {
        if ($templates === null || $templates === '' || $templates === []) {
            return null;
        }

        $decoded = is_string($templates) ? json_decode($templates, true) : $templates;

        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        return array_values(array_map(static fn ($id): int => (int) $id, $decoded));
    }
}
