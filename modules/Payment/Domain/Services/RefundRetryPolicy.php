<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Services;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Provider refund-idempotency RETENTION policy (P1-RF-02 follow-up —
 * retry & recovery; spec §3.3): whether an ambiguous provider outcome
 * (timeout / lost response / worker crash) may be resolved by REPLAYING
 * the exact same POST with the same operation key — and until when.
 *
 * This is a PROVIDER CAPABILITY, never a universal gateway rule:
 *
 *   PayPal documents (developer.paypal.com/api/rest/requests/, checked
 *   2026-12-24) that `PayPal-Request-Id` is stored "for a period of
 *   time" and — for the refund-captured-payment example — that "the
 *   user can make the call again with the same ID in the
 *   PayPal-Request-Id header for up to 45 days". We replay only within
 *   the documented window MINUS a conservative safety margin (never at
 *   the boundary): 45 − 5 = 40 days.
 *
 *   A provider WITHOUT a documented retention policy (the fake adapter,
 *   any future adapter until its docs are verified) answers "automatic
 *   replay NOT guaranteed" (null): an ambiguous outcome is NOT replayed
 *   as a blind POST; it routes to the resource-lookup / manual
 *   reconciliation posture instead.
 *
 * The window is measured from the persisted `first_provider_request_at`
 * (committed with the reservation BEFORE the first outbound call; never
 * reset on retry — resetting would renew a provider retention window
 * that may already have lapsed). A worker that crashes after persisting
 * the timestamp but before sending the request expires the window
 * conservatively EARLY — safe; the reverse (extending) is impossible.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundRetryPolicy
{
    /** PayPal's documented PayPal-Request-Id retention for captured-payment refunds (days). */
    public const PAYPAL_DOCUMENTED_RETENTION_DAYS = 45;

    /** Conservative margin subtracted from the documented window (never retry at the boundary). */
    public const CONSERVATIVE_MARGIN_DAYS = 5;

    private function __construct(
        public readonly string $provider,
        private readonly ?int $safeReplayDays,
    ) {
    }

    /**
     * The policy for a provider id: PayPal answers the documented window
     * minus margin; every other provider answers "replay not guaranteed".
     */
    public static function forProvider(string $provider): self
    {
        $provider = strtolower(trim($provider));

        if ($provider === 'paypal') {
            return new self(
                $provider,
                self::PAYPAL_DOCUMENTED_RETENTION_DAYS - self::CONSERVATIVE_MARGIN_DAYS,
            );
        }

        return new self($provider, null);
    }

    /** TRUE when the provider documents a retention window for key replay. */
    public function replayIsGuaranteed(): bool
    {
        return $this->safeReplayDays !== null;
    }

    /**
     * The last instant the same operation key may be REPLAYED safely
     * (null: automatic replay is not guaranteed for this provider).
     */
    public function safeReplayUntil(DateTimeInterface $firstRequestAt): ?DateTimeImmutable
    {
        if ($this->safeReplayDays === null) {
            return null;
        }

        $anchor = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s',
            $firstRequestAt->format('Y-m-d H:i:s'),
        );

        if ($anchor === false) {
            return null;
        }

        return $anchor->modify(sprintf('+%d days', $this->safeReplayDays));
    }

    /**
     * TRUE when the safe replay window is still open at the given moment
     * (an undocumented provider answers FALSE — never a blind replay).
     */
    public function replayWindowIsOpen(?DateTimeInterface $firstRequestAt, ?DateTimeInterface $at): bool
    {
        if ($this->safeReplayDays === null || $firstRequestAt === null || $at === null) {
            return false;
        }

        $safeUntil = $this->safeReplayUntil($firstRequestAt);

        return $safeUntil !== null && $at->getTimestamp() < $safeUntil->getTimestamp();
    }
}
