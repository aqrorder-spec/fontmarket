<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Checkout;

use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Infrastructure\Models\CheckoutSessionModel;
use Modules\Checkout\Infrastructure\Repositories\DatabaseCheckoutSessionRepository;
use Tests\Support\Checkout\CheckoutTestDatabase;
use Tests\Support\TestCase;

/**
 * PM1-CHK-01 remediation lane (PM-AUD-01 finding, 2026-12-28): the coupon
 * attach/detach writes are plain unconditional model updates — the
 * docblock contract "apply lane ONLY (initiated status)" is enforced by
 * the calling command's PRE-check, never by the write itself. The
 * remediation mirrors updateStatus's conditional discipline: both coupon
 * writes carry `WHERE status = expectedFrom` and report an
 * affected-rows verdict, so a coupon write racing a confirm onto a row
 * that just left 'initiated' moves NOTHING.
 *
 * RED against the 2026-12-28 baseline: the signature itself carries the
 * expected-status parameter — the old contract has nowhere to put it
 * (that failure IS the finding: the write has no status predicate).
 *
 * @covers PM1-CHK-01
 */
final class DatabaseCheckoutSessionRepositoryCouponGuardTest extends TestCase
{
    private const BUYER = 7;

    private DatabaseCheckoutSessionRepository $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        CheckoutTestDatabase::stageAll([self::BUYER]);

        $this->sessions = new DatabaseCheckoutSessionRepository(
            new CheckoutSessionModel(),
        );
    }

    protected function tearDown(): void
    {
        CheckoutTestDatabase::regressAll();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // updateCoupon — the conditional contract
    // ----------------------------------------------------------------

    public function testUpdateCouponOnAnInitiatedSessionMovesTheRow(): void
    {
        $sessionId = $this->session('initiated');

        $moved = $this->sessions->updateCoupon(
            $sessionId,
            CheckoutSessionStatus::INITIATED,
            'SAVE10',
            500,
            440,
            4000,
        );

        self::assertTrue($moved, 'The coupon write lands while the row still holds initiated.');

        $row = $this->row($sessionId);

        self::assertSame('SAVE10', $row['coupon_code']);
        self::assertSame(500, (int) $row['discount_minor']);
        self::assertSame(4000, (int) $row['total_minor']);
    }

    public function testUpdateCouponOnARacedPastInitiatedSessionMovesNothing(): void
    {
        // A confirm landed between the command's pre-check and this write:
        // the row's status left 'initiated' — the write must refuse.
        $sessionId = $this->session('confirmed');

        $moved = $this->sessions->updateCoupon(
            $sessionId,
            CheckoutSessionStatus::INITIATED,
            'SAVE10',
            500,
            440,
            4000,
        );

        self::assertFalse($moved, 'A session past initiated never accepts a coupon write.');

        $row = $this->row($sessionId);

        self::assertNull($row['coupon_code'], 'The raced row\'s coupon_code is untouched.');
        self::assertSame(0, (int) $row['discount_minor']);
        self::assertSame(0, (int) $row['total_minor']);
    }

    // ----------------------------------------------------------------
    // clearCoupon — the same conditional contract
    // ----------------------------------------------------------------

    public function testClearCouponOnAnInitiatedSessionMovesTheRow(): void
    {
        $sessionId = $this->session('initiated', ['coupon_code' => 'SAVE10', 'discount_minor' => 500, 'total_minor' => 4000]);

        $moved = $this->sessions->clearCoupon(
            $sessionId,
            CheckoutSessionStatus::INITIATED,
            0,
            495,
            4500,
        );

        self::assertTrue($moved);

        $row = $this->row($sessionId);

        self::assertNull($row['coupon_code'], 'The detach resets the coupon code.');
        self::assertSame(0, (int) $row['discount_minor']);
        self::assertSame(4500, (int) $row['total_minor']);
    }

    public function testClearCouponOnARacedPastInitiatedSessionMovesNothing(): void
    {
        $sessionId = $this->session('confirmed', ['coupon_code' => 'SAVE10', 'discount_minor' => 500, 'total_minor' => 4000]);

        $moved = $this->sessions->clearCoupon(
            $sessionId,
            CheckoutSessionStatus::INITIATED,
            0,
            495,
            4500,
        );

        self::assertFalse($moved);

        $row = $this->row($sessionId);

        self::assertSame('SAVE10', $row['coupon_code'], 'The raced row keeps its coupon state.');
        self::assertSame(500, (int) $row['discount_minor']);
        self::assertSame(4000, (int) $row['total_minor']);
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $overrides
     */
    private function session(string $status, array $overrides = []): int
    {
        return CheckoutTestDatabase::session(
            self::BUYER,
            'coupon-guard-' . $status . '-' . substr(uniqid('', true), 0, 8),
            array_merge(['status' => $status], $overrides),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $sessionId): array
    {
        $row = db()->table('checkout_sessions')->where('id', $sessionId)->limit(1)->get()->getRowArray();

        self::assertIsArray($row);

        return $row;
    }
}
