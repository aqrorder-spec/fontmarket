<?php

declare(strict_types=1);

namespace Modules\Cart\Infrastructure\Repositories;

use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;
use Modules\Cart\Domain\Entities\Cart;
use Modules\Cart\Infrastructure\Models\CartModel;

/**
 * CI4 implementation of the cart aggregate repository (CHK-001..006).
 *
 * Reads are explicit projections (never SELECT *); writes are bounded
 * column sets. deleteOlderThan() is the only multi-write method — items are
 * deleted before their carts (FK RESTRICT) inside one transaction
 * (transStart/transComplete with rollback on failure), with the cart ids
 * first selected under a strict updated_at cutoff + LIMIT so fresh carts
 * are never touched and the statement stays bounded on both MySQL and
 * SQLite (no DELETE ... LIMIT dialect dependence).
 *
 * The SINGLE-write methods (find/insert/update) stay transaction-free by
 * design — single statements are atomic on their own.
 *
 * @covers CHK-001 CHK-006
 */
final class DatabaseCartRepository implements CartRepositoryInterface
{
    /** Explicit projection — never SELECT * (PRD §27.2 rule 3). */
    private const PROJECTION = 'id, user_id, currency, created_at, updated_at';

    public function __construct(
        private readonly CartModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function findOrCreateForUser(int $userId, ?string $currency): Cart
    {
        $existing = $this->findForUser($userId);

        if ($existing !== null) {
            return $existing;
        }

        // Single insert — atomic by itself (no transaction needed).
        $this->model->insert([
            'user_id'  => $userId,
            'currency' => $currency,
        ]);

        return $this->findForUser($userId) ?? Cart::draft($userId, $currency);
    }

    public function findForUser(int $userId): ?Cart
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Cart::fromRow($row);
    }

    public function updateCurrency(int $cartId, ?string $currency): void
    {
        // Bounded update of the currency column only; updated_at refreshed so
        // the TTL cleanup clock reflects the change.
        $this->model->builder()
            ->where('id', $cartId)
            ->set('currency', $currency)
            ->set('updated_at', $this->clock->nowString())
            ->update();
    }

    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int
    {
        $limit = max(1, $limit);

        // Bounded id selection under the STRICT cutoff — fresh carts
        // (updated_at >= cutoff) are never candidates.
        $rows = $this->model->builder()
            ->select('id')
            ->where('updated_at <', $before->format('Y-m-d H:i:s'))
            ->orderBy('updated_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        $cartIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows,
        );

        if ($cartIds === []) {
            return 0;
        }

        // Two write statements (items, then carts — FK RESTRICT order):
        // one transaction, rollback on failure (spec: transStart/
        // transComplete for multi-write).
        $db = db_connect();
        $db->transStart();

        try {
            $db->table('cart_items')
                ->whereIn('cart_id', $cartIds)
                ->delete();

            $db->table('carts')
                ->whereIn('id', $cartIds)
                ->delete();

            $db->transComplete();
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }

        return count($cartIds);
    }
}
