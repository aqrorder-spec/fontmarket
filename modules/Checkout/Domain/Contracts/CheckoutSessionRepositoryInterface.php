<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Contracts;

use DateTimeImmutable;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;

/**
 * Checkout session persistence contract (CHK-001..004; PRD §10.7).
 *
 * Implementations: Modules\Checkout\Infrastructure\Repositories\
 * DatabaseCheckoutSessionRepository (CI4); unit lanes bind the in-memory
 * fake (Tests\Support\Checkout\InMemoryCheckoutSessionRepository).
 *
 * Immutability discipline (CHK-003 spirit): insert() is the only write of
 * the money/identity block; updateStatus() is the single post-insert
 * mutation path and may touch ONLY status, order_id, payment_attempt_ref
 * (and the framework-managed updated_at). A null optional argument means
 * "leave unchanged", never "clear".
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
interface CheckoutSessionRepositoryInterface
{
    public function find(int $sessionId): ?CheckoutSession;

    /**
     * Buyer-scoped lookup by public session ref — the IDOR read anchor
     * (foreign/unknown refs are indistinguishable: null).
     */
    public function findByRefAndBuyer(string $sessionRef, int $buyerId): ?CheckoutSession;

    /**
     * Idempotency-key lookup (CHK-004 replay diagnostics; null when the
     * key was never used).
     */
    public function findByIdempotencyKey(string $idempotencyKey): ?CheckoutSession;

    /**
     * Insert the initiation snapshot; returns the stored entity with id
     * and framework timestamps set.
     */
    public function insert(CheckoutSession $session): CheckoutSession;

    /**
     * The ONLY post-insert mutation: a state-machine move plus, at confirm
     * time, the placed order id and the issued payment attempt reference —
     * a CONDITIONAL transition (audit CHK-001, wave 3): the write carries
     * the expected source status and succeeds only while the row still
     * holds it (compare-and-set; zero affected rows -> false, the session
     * raced past the expected state and the caller surfaces the typed
     * transition failure).
     *
     * @param int|null    $orderId            set on the confirm move; null leaves the column unchanged
     * @param string|null $paymentAttemptRef  set on the confirm move; null leaves the column unchanged
     *
     * @return bool true when the row moved under this call's expected state
     */
    public function updateStatus(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        CheckoutSessionStatus $to,
        ?int $orderId = null,
        ?string $paymentAttemptRef = null,
    ): bool;

    /**
     * Coupon-attach mutation (MKT-001; the apply lane's ONLY write): set
     * the coupon code and the re-derived discount/total display pair —
     * CONDITIONAL on the row still holding $expectedFrom (PM1-CHK-01,
     * 2026-12-28): the write carries the expected source status and
     * reports its affected-row verdict, mirroring updateStatus — a coupon
     * write racing a confirm onto a row that just left the expected state
     * moves NOTHING and returns false (the caller surfaces the typed
     * transition failure). A zero-affected-rows verdict with the row still
     * holding $expectedFrom (a value-identical re-apply) counts as landed.
     *
     * @return bool true when the write landed on a row still in $expectedFrom
     */
    public function updateCoupon(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        string $couponCode,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool;

    /**
     * Coupon-detach mutation (apply lane ONLY): clear the coupon code and
     * reset the discount share to the no-promotion default — the SAME
     * conditional contract as updateCoupon (PM1-CHK-01: status predicate
     * + affected-rows verdict; a value-identical re-clear still counts as
     * landed while the row holds the expected status).
     *
     * @return bool true when the write landed on a row still in $expectedFrom
     */
    public function clearCoupon(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool;

    /**
     * Actionable sessions (initiated|confirmed) whose expires_at is in
     * the past — the expiry scheduler's selection, bounded by $limit,
     * oldest first, deterministic id tie-breaker.
     *
     * @return list<CheckoutSession>
     */
    public function listExpired(DateTimeImmutable $now, int $limit): array;
}
