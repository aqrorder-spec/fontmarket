<?php

declare(strict_types=1);

namespace Modules\Cart\Infrastructure\Repositories;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Common\Persistence\UniqueKeyViolation;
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
 * upsertQuantity (PM1-CART-01 remediation, 2026-12-28): the add-or-merge
 * is RACE-ATOMIC — the merge increment is computed INSIDE the single
 * UPDATE statement (CASE saturation), so parallel adds serialize on the
 * row lock and BOTH count (the old stale-read read-modify-write lost one
 * merge); a parallel FIRST-ADD that wins the triple UNIQUE between our
 * selection and our insert converges on the winner's row in a fresh
 * boundary (the failed statement poisons CI4's strict-mode status flag,
 * so the convergence never rides the poisoned transaction). Both CI4
 * failure shapes are handled: the thrown DatabaseException (transException
 * lanes) and the silent insertID=0 + flagged transStatus (the default
 * production/child posture — never a silent success).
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

    /**
     * Add-or-merge for the (cart, product, license option) triple
     * (PM1-CART-01 remediation, 2026-12-28).
     *
     * Race shape: (1) the statement-atomic conditional merge runs FIRST —
     * the increment is computed inside the single UPDATE statement
     * (`quantity = CASE WHEN quantity + :d > :cap THEN :cap ELSE quantity
     * + :d END` — the portable saturation twin of MySQL's LEAST), so
     * parallel merges serialize on the row lock and BOTH count; a
     * zero-match statement is a SUCCESSFUL statement (no status poison).
     * (2) The triple read AFTER the merge only selects the branch — the
     * merge VALUE never derives from it. (3) The absent-triple INSERT is
     * guarded by the UNIQUE triple key; a parallel first-add that commits
     * between our selection and our insert makes OUR insert fail — we
     * roll the (poisoned) boundary back and converge on the winner's row
     * in a FRESH boundary: merge + read + touch, the constraint itself
     * proving the row exists. One bounded retry: the convergence path
     * only UPDATEs, and an UPDATE cannot collide on the unique key.
     */
    public function upsertQuantity(int $cartId, int $productId, int $licenseOptionId, int $quantity, int $cap): int
    {
        $capFloor = max(1, $cap);

        $db = db_connect();
        $db->transStart();

        try {
            // (1) Statement-atomic merge — the lost-update window closed.
            $this->mergeByTriple($cartId, $productId, $licenseOptionId, $quantity, $capFloor);

            // (2) Branch selection INSIDE the boundary (the merge value
            // never derives from this read).
            $existing = $this->findByTriple($cartId, $productId, $licenseOptionId);

            if ($existing !== null) {
                $itemId = (int) $existing->id;
            } else {
                // (3) First-add INSERT (quantity already validated in
                // bounds by the command; the triple UNIQUE is the floor).
                try {
                    $this->model->insert([
                        'cart_id'            => $cartId,
                        'product_id'         => $productId,
                        'license_option_id'  => $licenseOptionId,
                        'quantity'           => $quantity,
                    ]);

                    $itemId = (int) $this->model->getInsertID();
                } catch (DatabaseException $collision) {
                    if (! UniqueKeyViolation::onTable($collision, 'cart_items')) {
                        throw $collision;
                    }

                    // The transException posture: the duplicate fired as
                    // an exception — converge on the racing winner.
                    $db->transRollback();

                    return $this->convergeOnRacingWinner($cartId, $productId, $licenseOptionId, $quantity, $capFloor);
                }

                if ($itemId <= 0) {
                    // The default posture: the statement failed SILENTLY
                    // (insertID 0 + a flagged transStatus — CI4's
                    // in-transaction swallow). Treat it as the racing
                    // collision until the convergence's verification read
                    // proves otherwise (fail-closed on a vanished row).
                    $db->transRollback();

                    return $this->convergeOnRacingWinner($cartId, $productId, $licenseOptionId, $quantity, $capFloor);
                }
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
     * Statement-atomic conditional merge by the triple: the increment is
     * computed inside the single UPDATE statement (CASE saturation — the
     * portable twin of MySQL's LEAST, which SQLite does not carry), so
     * parallel merges serialize on the row lock and BOTH count. A
     * zero-match statement is a successful statement (no status poison).
     */
    private function mergeByTriple(int $cartId, int $productId, int $licenseOptionId, int $quantity, int $capFloor): void
    {
        $merge = sprintf(
            'CASE WHEN quantity + %1$d > %2$d THEN %2$d ELSE quantity + %1$d END',
            $quantity,
            $capFloor,
        );

        $this->model->builder()
            ->where('cart_id', $cartId)
            ->where('product_id', $productId)
            ->where('license_option_id', $licenseOptionId)
            ->set('quantity', $merge, false)
            ->set('updated_at', $this->clock->nowString())
            ->update();
    }

    /**
     * Convergence after a lost first-add race: the constraint proved a
     * row with our triple exists — apply the merge to the WINNER's row in
     * a fresh boundary (the failed statement poisoned the previous one),
     * verify by read, and keep the parent cart's TTL clock honest.
     */
    private function convergeOnRacingWinner(int $cartId, int $productId, int $licenseOptionId, int $quantity, int $capFloor): int
    {
        $db = db_connect();
        $db->transStart();

        // The fresh boundary is a physical depth-0 BEGIN — start it from
        // a clean status flag (the same reset AtomicTransaction performs;
        // the poison stays with the rolled-back boundary above).
        $db->resetTransStatus();

        try {
            $this->mergeByTriple($cartId, $productId, $licenseOptionId, $quantity, $capFloor);

            $winner = $this->findByTriple($cartId, $productId, $licenseOptionId);

            if ($winner === null) {
                // Fail-closed: the unique anchor fired, so the row existed;
                // a vanished triple is a loud, typed impossibility — never
                // a silent success.
                throw new \RuntimeException(sprintf(
                    'cart_items triple (cart %d, product %d, option %d) vanished after a duplicate-key collision.',
                    $cartId,
                    $productId,
                    $licenseOptionId,
                ));
            }

            $this->touchCart($cartId);

            $db->transComplete();

            return (int) $winner->id;
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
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
