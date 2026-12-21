<?php

declare(strict_types=1);

namespace Modules\Cart\Application\DTO;

/**
 * Readonly view of ONE cart line (CHK-001/CHK-002): identifiers + quantity +
 * the LIVE server-resolved price fields. `inactive` rows are stale lines the
 * buyer still sees (product unpublished / option deactivated / price no
 * longer resolvable / currency drift) — they carry NULL price fields and
 * are excluded from the subtotal: never silently priced.
 *
 * All money fields are integer minor units + CHAR(3) currency (ADR-0010;
 * never floats).
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class CartItemView
{
    /**
     * @param int|null $unitPriceMinor  live unit price (null on inactive rows)
     * @param int|null $lineTotalMinor  unit * quantity (null on inactive rows)
     * @param string|null $currency     product currency (null on inactive rows)
     */
    public function __construct(
        public readonly int $itemId,
        public readonly int $productId,
        public readonly string $productSlug,
        public readonly string $productDisplayName,
        public readonly int $optionId,
        public readonly ?int $templateId,
        public readonly string $templateName,
        public readonly int $quantity,
        public readonly ?int $unitPriceMinor,
        public readonly ?int $lineTotalMinor,
        public readonly ?string $currency,
        public readonly bool $inactive,
    ) {
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'item_id'             => $this->itemId,
            'product_id'          => $this->productId,
            'product_slug'        => $this->productSlug,
            'product_display_name' => $this->productDisplayName,
            'option_id'           => $this->optionId,
            'template_id'         => $this->templateId,
            'template_name'       => $this->templateName,
            'quantity'            => $this->quantity,
            'unit_price_minor'    => $this->unitPriceMinor,
            'line_total_minor'    => $this->lineTotalMinor,
            'currency'            => $this->currency,
            'inactive'            => $this->inactive,
        ];
    }
}
