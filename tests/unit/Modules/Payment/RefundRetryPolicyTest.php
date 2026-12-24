<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use DateTimeImmutable;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Tests\Support\TestCase;

/**
 * Provider refund-idempotency retention policy tests (P1-RF-02 follow-up
 * — retry & recovery; ADR-0034).
 *
 * The policy is a PROVIDER CAPABILITY, never a universal rule: PayPal
 * documents a 45-day PayPal-Request-Id retention for captured-payment
 * refunds (developer.paypal.com/api/rest/requests/, re-checked
 * 2026-12-24); we replay only within the documented window MINUS a
 * conservative margin. A provider without a documented policy answers
 * "automatic replay not guaranteed" — an ambiguous outcome is never
 * blindly re-POSTed for such a provider.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundRetryPolicyTest extends TestCase
{
    private const FIRST_REQUEST_AT = '2026-12-01 08:00:00';

    public function testPayPalAnswersTheDocumentedWindowMinusTheConservativeMargin(): void
    {
        $policy = RefundRetryPolicy::forProvider('paypal');

        $this->assertTrue($policy->replayIsGuaranteed());
        $this->assertSame(
            RefundRetryPolicy::PAYPAL_DOCUMENTED_RETENTION_DAYS - RefundRetryPolicy::CONSERVATIVE_MARGIN_DAYS,
            40,
            'The provider docs (checked 2026-12-24) document 45 days; the margin is 5.',
        );

        $safeUntil = $policy->safeReplayUntil(new DateTimeImmutable(self::FIRST_REQUEST_AT));

        $this->assertSame('2027-01-10 08:00:00', $safeUntil->format('Y-m-d H:i:s'), 'First request + 40 days, never the bare boundary.');
    }

    public function testThePayPalReplayWindowIsOpenBeforeAndClosedAfterTheSafeBoundary(): void
    {
        $policy = RefundRetryPolicy::forProvider('paypal');
        $first  = new DateTimeImmutable(self::FIRST_REQUEST_AT);

        $this->assertTrue($policy->replayWindowIsOpen($first, new DateTimeImmutable('2026-12-24 08:00:00')));
        $this->assertTrue($policy->replayWindowIsOpen($first, new DateTimeImmutable('2027-01-09 23:59:59')));

        // at + 40 days exactly: CLOSED (never retry at the boundary)
        $this->assertFalse($policy->replayWindowIsOpen($first, new DateTimeImmutable('2027-01-10 08:00:00')));
        $this->assertFalse($policy->replayWindowIsOpen($first, new DateTimeImmutable('2027-02-24 08:00:00')));
    }

    public function testAProviderWithoutADocumentedPolicyNeverAnswersAReplayWindow(): void
    {
        foreach (['fake', 'midtrans', 'xendit', ''] as $provider) {
            $policy = RefundRetryPolicy::forProvider($provider);

            $this->assertFalse($policy->replayIsGuaranteed(), $provider);
            $this->assertNull($policy->safeReplayUntil(new DateTimeImmutable(self::FIRST_REQUEST_AT)), $provider);
            $this->assertFalse(
                $policy->replayWindowIsOpen(new DateTimeImmutable(self::FIRST_REQUEST_AT), new DateTimeImmutable('2026-12-24 08:00:00')),
                $provider . ': no documented retention -> automatic replay not guaranteed.',
            );
        }
    }

    public function testAMissingFirstRequestAnchorNeverAnswersAnOpenWindow(): void
    {
        $policy = RefundRetryPolicy::forProvider('paypal');

        // A legacy row with NO persisted anchor cannot prove a window: the
        // conservative answer is closed (manual recovery posture), never a
        // replay on an unmeasured window.
        $this->assertFalse($policy->replayWindowIsOpen(null, new DateTimeImmutable('2026-12-24 08:00:00')));
    }
}
