<?php

declare(strict_types=1);

namespace Modules\Checkout\Infrastructure\Repositories;

use DateTimeImmutable;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Infrastructure\Models\CheckoutSessionModel;

/**
 * CI4 implementation of the checkout session repository (CHK-001..004).
 *
 * Every read uses an EXPLICIT column projection (PRD §27.2 rule 3 — no
 * SELECT * on known read paths) with deterministic order. Writes:
 *   - insert(): the initiation snapshot row (the money/identity block
 *     has no other write path);
 *   - updateStatus(): the ONLY post-insert mutation — status plus the
 *     order id / payment attempt reference columns at confirm time.
 *     A null optional leaves the column unchanged (never clears it).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class DatabaseCheckoutSessionRepository implements CheckoutSessionRepositoryInterface
{
    /** Entity-hydration projection (full session row). */
    private const PROJECTION = 'id, session_ref, buyer_id, cart_snapshot, currency, '
        . 'subtotal_minor, discount_minor, fee_minor, tax_minor, total_minor, status, '
        . 'idempotency_key, order_id, payment_attempt_ref, coupon_code, created_at, updated_at, expires_at';

    public function __construct(
        private readonly CheckoutSessionModel $model,
    ) {
    }

    public function find(int $sessionId): ?CheckoutSession
    {
        /** @var CheckoutSession|null $session entity via model returnType + reconstruct() seam */
        $session = $this->model->find($sessionId);

        return $session instanceof CheckoutSession ? $session : null;
    }

    public function findByRefAndBuyer(string $sessionRef, int $buyerId): ?CheckoutSession
    {
        $row = $this->builder()
            ->select(self::PROJECTION)
            ->where('session_ref', $sessionRef)
            ->where('buyer_id', $buyerId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CheckoutSession::fromRow($row);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?CheckoutSession
    {
        $row = $this->builder()
            ->select(self::PROJECTION)
            ->where('idempotency_key', $idempotencyKey)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CheckoutSession::fromRow($row);
    }

    /**
     * Insert the initiation snapshot; the model timestamp layer stamps
     * created_at/updated_at, the insert id is read back onto the entity.
     */
    public function insert(CheckoutSession $session): CheckoutSession
    {
        $this->model->insert($session->toInsertRow());

        $sessionId = (int) $this->model->getInsertID();

        $stored = $this->find($sessionId);

        if ($stored === null) {
            // Defensive: an unreadable insert is a hard failure, never a
            // silent partial state (the caller is inside a transaction).
            throw new \RuntimeException(sprintf('Checkout session #%d was not readable after insert.', $sessionId));
        }

        return $stored;
    }

    /**
     * The ONLY post-insert mutation (CHK-003 spirit): the state-machine
     * move plus, at confirm time, the order id and payment attempt
     * reference — a CONDITIONAL transition (audit CHK-001, wave 3): the
     * UPDATE carries `WHERE status = expected_from` and reports its
     * affected-row count, so a session raced past the expected state by
     * a concurrent writer moves NOTHING and returns false (the caller
     * surfaces the typed transition failure instead of stomping).
     *
     * @return bool true when this call moved the row
     */
    public function updateStatus(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        CheckoutSessionStatus $to,
        ?int $orderId = null,
        ?string $paymentAttemptRef = null,
    ): bool {
        $data = ['status' => $to->value];

        if ($orderId !== null) {
            $data['order_id'] = $orderId;
        }

        if ($paymentAttemptRef !== null) {
            $data['payment_attempt_ref'] = $paymentAttemptRef;
        }

        $this->builder()
            ->where('id', $sessionId)
            ->where('status', $expectedFrom->value)
            ->update($data);

        return $this->model->db()->affectedRows() > 0;
    }

    /**
     * Coupon-attach mutation (MKT-001; the apply lane's ONLY write) —
     * CONDITIONAL on the row still holding $expectedFrom (PM1-CHK-01,
     * 2026-12-28), mirroring updateStatus: the UPDATE carries
     * `WHERE status = expected_from` and reports its affected-row verdict,
     * so a coupon write racing a confirm onto a row that just left the
     * expected state moves NOTHING and returns false. The model timestamp
     * layer refreshes updated_at automatically.
     *
     * A zero-affected-rows verdict is disambiguated by a status re-read:
     * a row STILL in $expectedFrom whose values were already identical
     * (a value-identical re-apply) counts as landed; a row that moved (or
     * is absent) answers false.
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
    ): bool {
        $this->builder()
            ->where('id', $sessionId)
            ->where('status', $expectedFrom->value)
            ->update([
                'coupon_code'    => $couponCode,
                'discount_minor' => $discountMinor,
                'tax_minor'      => $taxMinor,
                'total_minor'    => $totalMinor,
            ]);

        if ($this->model->db()->affectedRows() > 0) {
            return true;
        }

        return $this->stillHolds($sessionId, $expectedFrom);
    }

    /**
     * Coupon-detach mutation (apply lane ONLY) — the SAME conditional
     * contract (PM1-CHK-01): code back to NULL and the discount back to
     * the no-promotion default, guarded by `WHERE status = expected_from`
     * with the affected-row verdict (a value-identical re-clear still
     * counts as landed while the row holds the expected status).
     *
     * @return bool true when the write landed on a row still in $expectedFrom
     */
    public function clearCoupon(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool {
        $this->builder()
            ->where('id', $sessionId)
            ->where('status', $expectedFrom->value)
            ->update([
                'coupon_code'    => null,
                'discount_minor' => $discountMinor,
                'tax_minor'      => $taxMinor,
                'total_minor'    => $totalMinor,
            ]);

        if ($this->model->db()->affectedRows() > 0) {
            return true;
        }

        return $this->stillHolds($sessionId, $expectedFrom);
    }

    /**
     * Zero-affected-rows disambiguation (PM1-CHK-01): the row's CURRENT
     * status decides — still $expectedFrom means the write was a
     * value-identical no-op that landed; anything else (moved, or absent)
     * means the write moved nothing.
     */
    private function stillHolds(int $sessionId, CheckoutSessionStatus $expectedFrom): bool
    {
        $row = $this->builder()
            ->select('status')
            ->where('id', $sessionId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null && (string) $row['status'] === $expectedFrom->value;
    }

    /**
     * Actionable sessions whose TTL elapsed: oldest first, bounded by
     * $limit, deterministic id tie-breaker (PRD §27.2 rules 3/6-7).
     *
     * @return list<CheckoutSession>
     */
    public function listExpired(DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->whereIn('status', [
                CheckoutSessionStatus::INITIATED->value,
                CheckoutSessionStatus::CONFIRMED->value,
            ])
            ->where('expires_at IS NOT NULL')
            ->where('expires_at <', $now->format('Y-m-d H:i:s'))
            ->orderBy('expires_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): CheckoutSession => CheckoutSession::fromRow($row), $rows);
    }

    /**
     * Fresh query builder off the model (no shared state between calls).
     */
    private function builder(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->model->builder();
    }
}
