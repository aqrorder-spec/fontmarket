<?php

declare(strict_types=1);

namespace Tests\Support\Cart;

use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Entities\CartItem;

/**
 * In-memory CartItemRepositoryInterface fake for the Cart unit lane
 * (WAV-01: authored, never executed in this environment). Models the
 * row-level semantics: triple-keyed upsert with saturation cap, IDOR-safe
 * user-scoped item lookup (through the paired cart fake — mirror of the
 * join in the database repository), per-cart listing/counting, deletes.
 *
 * Cart-invariant maintenance (parent updated_at/currency reset) is asserted
 * against the DATABASE implementation in the integration lane — this fake
 * models item-row behavior only, so command logic is exercised without a
 * database.
 */
final class InMemoryCartItemRepository implements CartItemRepositoryInterface
{
    /** @var array<int, array{id: int, cart_id: int, product_id: int, license_option_id: int, quantity: int}> */
    private array $items = [];

    private int $nextId = 1;

    private ?InMemoryCartRepository $carts = null;

    /**
     * @param list<array{cart_id?: int, product_id?: int, license_option_id?: int, quantity?: int}> $seed
     */
    public function __construct(array $seed = [], ?InMemoryCartRepository $carts = null)
    {
        $this->carts = $carts;

        foreach ($seed as $row) {
            $id = $this->nextId++;

            $this->items[$id] = [
                'id'                 => $id,
                'cart_id'            => (int) ($row['cart_id'] ?? 1),
                'product_id'         => (int) ($row['product_id'] ?? 1),
                'license_option_id' => (int) ($row['license_option_id'] ?? 1),
                'quantity'           => (int) ($row['quantity'] ?? 1),
            ];
        }
    }

    public function findItemWithCart(int $itemId, int $userId): ?CartItem
    {
        foreach ($this->items as $row) {
            if ($row['id'] === $itemId && $this->cartBelongsToUser($row['cart_id'], $userId)) {
                return $this->entity($row);
            }
        }

        return null;
    }

    public function listForCart(int $cartId): array
    {
        $rows = array_values(array_filter(
            $this->items,
            static fn (array $row): bool => $row['cart_id'] === $cartId,
        ));

        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return array_map(
            fn (array $row): CartItem => $this->entity($row),
            $rows,
        );
    }

    public function insert(CartItem $item): int
    {
        $id = $this->nextId++;

        $this->items[$id] = [
            'id'                 => $id,
            'cart_id'            => $item->cartId,
            'product_id'         => $item->productId,
            'license_option_id' => $item->licenseOptionId,
            'quantity'           => $item->quantity,
        ];

        return $id;
    }

    public function upsertQuantity(int $cartId, int $productId, int $licenseOptionId, int $quantity, int $cap): int
    {
        foreach ($this->items as $row) {
            if ($row['cart_id'] === $cartId
                && $row['product_id'] === $productId
                && $row['license_option_id'] === $licenseOptionId) {
                $this->items[$row['id']]['quantity'] = min($row['quantity'] + $quantity, max(1, $cap));

                return $row['id'];
            }
        }

        $id = $this->nextId++;

        $this->items[$id] = [
            'id'                 => $id,
            'cart_id'            => $cartId,
            'product_id'         => $productId,
            'license_option_id' => $licenseOptionId,
            'quantity'           => $quantity,
        ];

        return $id;
    }

    public function updateQuantity(int $itemId, int $quantity): void
    {
        if (isset($this->items[$itemId])) {
            $this->items[$itemId]['quantity'] = $quantity;
        }
    }

    public function delete(int $itemId): void
    {
        unset($this->items[$itemId]);
    }

    public function deleteForCart(int $cartId): int
    {
        $deleted = 0;

        foreach ($this->items as $row) {
            if ($row['cart_id'] === $cartId) {
                unset($this->items[$row['id']]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function countForCart(int $cartId): int
    {
        return count(array_filter(
            $this->items,
            static fn (array $row): bool => $row['cart_id'] === $cartId,
        ));
    }

    /**
     * Cart ownership through the paired cart fake (the same composition the
     * commands use in production wiring); unpaired fakes resolve ownership
     * permissively so the item-row behavior stays testable in isolation.
     */
    private function cartBelongsToUser(int $cartId, int $userId): bool
    {
        if ($this->carts === null) {
            return true;
        }

        return $this->carts->findForUser($userId)?->id === $cartId;
    }

    /**
     * @param array{id: int, cart_id: int, product_id: int, license_option_id: int, quantity: int} $row
     */
    private function entity(array $row): CartItem
    {
        return CartItem::fromRow($row);
    }
}
