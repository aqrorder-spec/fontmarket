<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Contracts;

use DateTimeImmutable;
use Modules\Cart\Domain\Entities\Cart;

/**
 * Cart aggregate persistence contract (CHK-001..006; PRD §6.5).
 *
 * One cart per user (UNIQUE carts.user_id); the cart is created lazily on
 * the first add-to-cart and its resolved currency is maintained by the
 * ITEM repository's invariant keepers (a cart only owns identity + the
 * currency snapshot; the price-free discipline means NOTHING money-shaped
 * is stored here — CHK-002).
 *
 * Implementations (CI4 `DatabaseCartRepository`; test lane
 * `Tests\Support\Cart\InMemoryCartRepository`):
 *  - reads are explicit projections (never SELECT *);
 *  - `deleteOlderThan` is the TTL cleanup seam (CHK-006): it deletes the
 *    carts' items first and the carts second (FK RESTRICT) in ONE
 *    transaction, strictly-older-than the cutoff, bounded by `$limit` —
 *    fresh carts are never touched and repeated runs converge to 0
 *    (idempotent).
 *
 * No IDOR gate lives here: ownership scoping is the commands' job (they
 * always key by user id; see AddItemToCart/ClearCart).
 *
 * @covers CHK-001 CHK-006
 */
interface CartRepositoryInterface
{
    /**
     * The user's cart, creating it lazily on first add (one cart per user).
     * `$currency` seeds the resolved currency only when the row is NEW — an
     * existing cart keeps its resolved currency (mismatch handling belongs
     * to the command layer: AddItemToCart trips CurrencyMismatch before
     * reaching this seam).
     */
    public function findOrCreateForUser(int $userId, ?string $currency): Cart;

    /** The user's cart; null when none exists yet (an empty read is 200, not 404). */
    public function findForUser(int $userId): ?Cart;

    /**
     * Reset the cart's resolved currency (null clears it — used when a cart
     * empties; the next first item resolves it again). Bounded single-column
     * update; implementations refresh updated_at so the TTL clock stays honest.
     */
    public function updateCurrency(int $cartId, ?string $currency): void;

    /**
     * TTL cleanup (CHK-006): delete carts (with their items) whose
     * updated_at is strictly older than $before, at most $limit carts per
     * call. Returns the number of carts deleted this call; the cleanup
     * command loops while a full batch signals more may remain.
     */
    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int;
}
