<?php

declare(strict_types=1);

namespace Modules\Cart\Application\DTO;

/**
 * Readonly buyer-facing cart aggregate view (CHK-001/CHK-002) returned by
 * CartReadQuery::forUser(): the item rows plus the SERVER-SUMMED subtotal
 * (never a client sum) and the cart's resolved currency.
 *
 * Empty carts (or no cart yet) produce the ::empty() view — the read path
 * is total: no exceptions for absence.
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class CartView
{
    /**
     * @param list<CartItemView> $items
     * @param string|null $currency resolved cart currency (null while empty)
     */
    public function __construct(
        public readonly array $items,
        public readonly int $subtotalMinor,
        public readonly ?string $currency,
        public readonly int $itemCount,
    ) {
    }

    public static function empty(): self
    {
        return new self([], 0, null, 0);
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload (items flattened)
     */
    public function toArray(): array
    {
        return [
            'items'         => array_map(
                static fn (CartItemView $item): array => $item->toArray(),
                $this->items,
            ),
            'subtotal_minor' => $this->subtotalMinor,
            'currency'      => $this->currency,
            'item_count'    => $this->itemCount,
        ];
    }
}
