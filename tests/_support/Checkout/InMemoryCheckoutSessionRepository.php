<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use DateTimeImmutable;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;

/**
 * In-memory persistence fake for the Checkout module unit lane (WAV-01:
 * authored, never executed). Implements the full repository surface over
 * one in-memory array so InitiateCheckout / ConfirmCheckout /
 * AbandonCheckout / CheckoutSessionQuery run without a database.
 *
 * Semantics mirrored from the Database implementation:
 *   - insert(): returns the stored entity with id + timestamps set;
 *   - updateStatus(): the ONLY post-insert mutation (null optionals
 *     leave the columns unchanged, never clear them);
 *   - listExpired(): actionable statuses only, expires_at in the past,
 *     oldest first, bounded by the limit.
 */
final class InMemoryCheckoutSessionRepository implements CheckoutSessionRepositoryInterface
{
    /** @var array<int, array<string, mixed>> session rows */
    public array $rows = [];

    private int $nextId = 1;

    public function find(int $sessionId): ?CheckoutSession
    {
        return isset($this->rows[$sessionId]) ? CheckoutSession::fromRow($this->rows[$sessionId]) : null;
    }

    public function findByRefAndBuyer(string $sessionRef, int $buyerId): ?CheckoutSession
    {
        foreach ($this->rows as $row) {
            if ($row['session_ref'] === $sessionRef && $row['buyer_id'] === $buyerId) {
                return CheckoutSession::fromRow($row);
            }
        }

        return null;
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?CheckoutSession
    {
        foreach ($this->rows as $row) {
            if ($row['idempotency_key'] === $idempotencyKey) {
                return CheckoutSession::fromRow($row);
            }
        }

        return null;
    }

    public function insert(CheckoutSession $session): CheckoutSession
    {
        $sessionId = $this->nextId++;

        $row            = $session->toInsertRow();
        $row['id']      = $sessionId;
        $row['created_at'] = '2026-12-18 12:00:00';
        $row['updated_at'] = '2026-12-18 12:00:00';

        $this->rows[$sessionId] = $row;

        return CheckoutSession::fromRow($row);
    }

    /**
     * PM1-CHK-01 (2026-12-28): the conditional contract — the write lands
     * only while the row still holds $expectedFrom, mirroring the database
     * implementation's status predicate + verdict.
     */
    public function updateCoupon(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        string $couponCode,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool {
        if (! isset($this->rows[$sessionId])
            || $this->rows[$sessionId]['status'] !== $expectedFrom->value
        ) {
            return false;
        }

        $this->rows[$sessionId]['coupon_code']    = $couponCode;
        $this->rows[$sessionId]['discount_minor'] = $discountMinor;
        $this->rows[$sessionId]['tax_minor']     = $taxMinor;
        $this->rows[$sessionId]['total_minor']    = $totalMinor;
        $this->rows[$sessionId]['updated_at']     = '2026-12-21 12:05:00';

        return true;
    }

    /**
     * PM1-CHK-01: the same conditional contract for the detach lane.
     */
    public function clearCoupon(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool {
        if (! isset($this->rows[$sessionId])
            || $this->rows[$sessionId]['status'] !== $expectedFrom->value
        ) {
            return false;
        }

        $this->rows[$sessionId]['coupon_code']    = null;
        $this->rows[$sessionId]['discount_minor'] = $discountMinor;
        $this->rows[$sessionId]['tax_minor']     = $taxMinor;
        $this->rows[$sessionId]['total_minor']    = $totalMinor;
        $this->rows[$sessionId]['updated_at']     = '2026-12-21 12:05:00';

        return true;
    }

    public function updateStatus(
        int $sessionId,
        CheckoutSessionStatus $expectedFrom,
        CheckoutSessionStatus $to,
        ?int $orderId = null,
        ?string $paymentAttemptRef = null,
    ): bool {
        if (! isset($this->rows[$sessionId])
            || $this->rows[$sessionId]['status'] !== $expectedFrom->value
        ) {
            // Conditional transition (CHK-001, wave 3): the row is not in
            // the expected source state — NOTHING moves.
            return false;
        }

        $this->rows[$sessionId]['status'] = $to->value;

        if ($orderId !== null) {
            $this->rows[$sessionId]['order_id'] = $orderId;
        }

        if ($paymentAttemptRef !== null) {
            $this->rows[$sessionId]['payment_attempt_ref'] = $paymentAttemptRef;
        }

        $this->rows[$sessionId]['updated_at'] = '2026-12-18 12:05:00';

        return true;
    }

    public function listExpired(DateTimeImmutable $now, int $limit): array
    {
        $cutoff = $now->format('Y-m-d H:i:s');

        $expired = [];

        foreach ($this->rows as $row) {
            $status = (string) $row['status'];

            $actionable = $status === CheckoutSessionStatus::INITIATED->value
                || $status === CheckoutSessionStatus::CONFIRMED->value;

            $expiresAt = (string) ($row['expires_at'] ?? '');

            if ($actionable && $expiresAt !== '' && $expiresAt < $cutoff) {
                $expired[] = $row;
            }
        }

        usort($expired, static fn (array $a, array $b): int => [(string) $a['expires_at'], (int) $a['id']]
            <=> [(string) $b['expires_at'], (int) $b['id']]);

        return array_map(
            static fn (array $row): CheckoutSession => CheckoutSession::fromRow($row),
            array_slice($expired, 0, max(1, $limit)),
        );
    }
}
