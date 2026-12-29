<?php

declare(strict_types=1);

namespace Tests\Support\Promotion;

use Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Exceptions\CouponExhausted;

/**
 * Test double for the frozen CouponRedemptionRecorderInterface seam
 * consumed by Checkout's confirm transaction: records every record() call
 * for field-level assertions (idempotence behavior itself lives in the
 * real recorder + repository).
 */
final class SpyCouponRedemptionRecorder implements CouponRedemptionRecorderInterface
{
    /** @var list<array{evaluation: CouponEvaluation, order: int, buyer: int}> */
    public array $calls = [];

    /** PM5-REM-01: when set, the claim refuses with this typed failure (the "last slot gone" shape). */
    public ?CouponExhausted $refuse = null;

    public function record(CouponEvaluation $evaluation, int $orderId, int $buyerId): void
    {
        $this->calls[] = [
            'evaluation' => $evaluation,
            'order'      => $orderId,
            'buyer'      => $buyerId,
        ];

        if ($this->refuse !== null) {
            throw $this->refuse;
        }
    }
}
