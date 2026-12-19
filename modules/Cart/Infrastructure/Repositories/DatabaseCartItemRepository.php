<?php

declare(strict_types=1);

namespace Modules\Cart\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Entities\CartItem;
use Modules\Cart\Infrastructure\Models\CartItemModel;

/**
 * CI4 implementation of the cart item repository (CHK-001..006).
 *
 * Reads are explicit projections (never SELECT *); findItemWithCart joins
 * the owning cart and filters by user_id so item ids never leak across
 * carts (IDOR floor).
 *
 * Every mutating method maintains the PARENT CART's invariants inside the
 * same transaction as the item write (multi-write → transStart/
 * transComplete with rollback on failure, per the module spec):
 *   - carts.updated_at is refreshed (keeps the TTL cleanup clock honest —
 *     a busy cart is never "old"; CHK-006);
 *   - the resolved carts.currency resets when the cart becomes empty
 *     (an emptied cart has no currency — the next first item resolves it).
 * Builder writes bypass model events, so updated_at is set explicitly; the
 * injected Clock is the single timestamp source for those touches (model
 * inserts keep their framework-managed timestamps).
 *
 * @covers CHK-003 CHK-004 CHK-005 CHK-006
 */
final class DatabaseCartItemRepository implements CartItemRepositoryInterface
{
    /** Explicit projection — never SELECT * (PRD §27.2 rule 3). */
    private const PROJECTION = 'cart_items.id, cart_items.cart_id, cart_items.product_id, '
        . 'cart_items.license_option_id, cart_items.quantity, cart_items.created_at, cart_items.updated_at';

    public function __construct(
        private readonly CartItemModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function findItemWithCart(int $itemId, int $userId): ?CartItem
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->join('carts', 'carts.id = cart_items.cart_id', 'INNER')
            ->where('cart_items.id', $itemId)
            ->where('carts.user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CartItem::fromRow($row);
    }

    public function listForCart(int $cartId): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('cart_items.cart_id', $cartId)
            ->orderBy('cart_items.id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): CartItem => CartItem::fromRow($row),
            $rows,
        );
    }

    public function insert(CartItem $item): int
    {
        $db = db_connect();
        $db->transStart();

        try {
            $this->model->insert($item->toRow());

            $itemId = (int) $this->model->getInsertID();

            $this->touchCart($item->cartId);

            $db->transComplete();

            return $itemId;
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }

    public function upsertQuantity(int $cartId, int $productId, int $licenseOptionId, int $quantity, int $cap): int
    {
        $existing = $this->findByTriple($cartId, $productId, $licenseOptionId);

        $db = db_connect();
        $db->transStart();

        try {
            if ($existing === null) {
                $this->model->insert([
                    'cart_id'            => $cartId,
                    'product_id'         => $productId,
                    'license_option_id' => $licenseOptionId,
                    'quantity'           => $quantity,
                ]);

                $itemId = (int) $this->model->getInsertID();
            } else {
                $itemId = (int) ($existing->id ?? 0);

                $this->model->builder()
                    ->where('id', $itemId)
                    ->set('quantity', min($existing->quantity + $quantity, max(1, $cap)))
                    ->set('updated_at', $this->clock->nowString())
                    ->update();
            }

            $this->touchCart($cartId);

            $db->transComplete();

            return $itemId;
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }

    public function updateQuantity(int $itemId, int $quantity): void
    {
        $cartId = $this->cartIdOf($itemId);

        if ($cartId === null) {
            // Callers pre-verify existence (findItemWithCart); a row that
            // vanished mid-flight is a bounded no-op.
            return;
        }

        $db = db_connect();
        $db->transStart();

        try {
            $this->model->builder()
                ->where('id', $itemId)
                ->set('quantity', $quantity)
                ->set('updated_at', $this->clock->nowString())
                ->update();

            $this->touchCart($cartId);

            $db->transComplete();
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }

    public function delete(int $itemId): void
    {
        $cartId = $this->cartIdOf($itemId);

        if ($cartId === null) {
            return; // bounded no-op (see updateQuantity note)
        }

        $now = $this->clock->nowString();
        $db  = db_connect();
        $db->transStart();

        try {
            $this->model->builder()
                ->where('id', $itemId)
                ->delete();

            // Cart invariant maintenance: TTL freshness + currency reset
            // when the cart empties (single guarded statements).
            $db->table('carts')
                ->where('id', $cartId)
                ->set('updated_at', $now)
                ->update();

            // Raw subquery: table names MUST be prefixed manually — raw
            // where() strings bypass CI4's prefixing, and an unprefixed name
            // ("no such table") fails the statement INSIDE the transaction,
            // which makes transComplete() roll back the whole delete.
            $cartItemsTable = $db->prefixTable('cart_items');
            $cartsTable     = $db->prefixTable('carts');

            $db->table('carts')
                ->where('id', $cartId)
                ->where("NOT EXISTS (SELECT 1 FROM {$cartItemsTable} WHERE {$cartItemsTable}.cart_id = {$cartsTable}.id)", null, false)
                ->set('currency', null)
                ->update();

            $db->transComplete();
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }

    public function deleteForCart(int $cartId): int
    {
        $now = $this->clock->nowString();
        $db  = db_connect();
        $db->transStart();

        try {
            $db->table('cart_items')
                ->where('cart_id', $cartId)
                ->delete();

            $deleted = (int) $db->affectedRows();

            // An emptied cart has no resolved currency (single bounded update).
            $db->table('carts')
                ->where('id', $cartId)
                ->set('currency', null)
                ->set('updated_at', $now)
                ->update();

            $db->transComplete();

            return $deleted;
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }

    public function countForCart(int $cartId): int
    {
        return (int) $this->model->builder()
            ->where('cart_id', $cartId)
            ->countAllResults();
    }

    // ----------------------------------------------------------------
    // Internals
    // ----------------------------------------------------------------

    private function findByTriple(int $cartId, int $productId, int $licenseOptionId): ?CartItem
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('cart_id', $cartId)
            ->where('product_id', $productId)
            ->where('license_option_id', $licenseOptionId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CartItem::fromRow($row);
    }

    private function cartIdOf(int $itemId): ?int
    {
        $row = $this->model->builder()
            ->select('cart_id')
            ->where('id', $itemId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : (int) $row['cart_id'];
    }

    /**
     * Refresh the parent cart's updated_at (TTL clock — CHK-006). Must run
     * inside the caller's transaction (same shared connection).
     */
    private function touchCart(int $cartId): void
    {
        db_connect()->table('carts')
            ->where('id', $cartId)
            ->set('updated_at', $this->clock->nowString())
            ->update();
    }
}
