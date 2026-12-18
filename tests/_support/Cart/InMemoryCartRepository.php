<?php

declare(strict_types=1);

namespace Tests\Support\Cart;

use DateTimeImmutable;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;
use Modules\Cart\Domain\Entities\Cart;

/**
 * In-memory CartRepositoryInterface fake for the Cart unit lane (WAV-01:
 * authored, never executed in this environment). Row-level semantics only —
 * the cart-invariant maintenance (currency reset) is asserted against the
 * DATABASE implementation in the integration lane; this fake models
 * find/create/update/cleanup row behavior.
 *
 * Internal rows keep updated_at as DateTimeImmutable so deleteOlderThan()
 * cutoff comparisons are exact (strictly-older-than, batched, fresh carts
 * untouched — mirroring DatabaseCartRepository).
 */
final class InMemoryCartRepository implements CartRepositoryInterface
{
    /** @var array<int, array{id: int, user_id: int, currency: ?string, updated_at: DateTimeImmutable}> */
    private array $carts = [];

    private int $nextId = 1;

    /**
     * @param array<int, array{user_id?: int, currency?: ?string, updated_at?: DateTimeImmutable}> $seed
     */
    public function __construct(array $seed = [])
    {
        foreach ($seed as $row) {
            $id = $this->nextId++;

            $this->carts[$id] = [
                'id'         => $id,
                'user_id'    => (int) ($row['user_id'] ?? 1),
                'currency'   => $row['currency'] ?? null,
                'updated_at' => $row['updated_at'] ?? new DateTimeImmutable('2026-12-18 12:00:00'),
            ];
        }
    }

    public function findOrCreateForUser(int $userId, ?string $currency): Cart
    {
        foreach ($this->carts as $row) {
            if ($row['user_id'] === $userId) {
                return $this->entity($row);
            }
        }

        $id = $this->nextId++;

        $this->carts[$id] = [
            'id'         => $id,
            'user_id'    => $userId,
            'currency'   => $currency,
            'updated_at' => new DateTimeImmutable('2026-12-18 12:00:00'),
        ];

        return $this->entity($this->carts[$id]);
    }

    public function findForUser(int $userId): ?Cart
    {
        foreach ($this->carts as $row) {
            if ($row['user_id'] === $userId) {
                return $this->entity($row);
            }
        }

        return null;
    }

    public function updateCurrency(int $cartId, ?string $currency): void
    {
        if (isset($this->carts[$cartId])) {
            $this->carts[$cartId]['currency'] = $currency;
        }
    }

    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int
    {
        $limit = max(1, $limit);
        $deleted = 0;

        foreach ($this->carts as $row) {
            if ($deleted >= $limit) {
                break;
            }

            // Strictly-older-than cutoff: fresh carts are never touched.
            if ($row['updated_at'] < $before) {
                unset($this->carts[$row['id']]);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param array{id: int, user_id: int, currency: ?string, updated_at: DateTimeImmutable} $row
     */
    private function entity(array $row): Cart
    {
        return Cart::fromRow([
            'id'         => $row['id'],
            'user_id'    => $row['user_id'],
            'currency'   => $row['currency'],
            'created_at' => $row['updated_at']->format('Y-m-d H:i:s'),
            'updated_at' => $row['updated_at']->format('Y-m-d H:i:s'),
        ]);
    }
}
