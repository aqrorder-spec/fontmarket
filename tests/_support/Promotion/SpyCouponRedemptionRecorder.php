<?php

declare(strict_types=1);

namespace Tests\Support\Promotion;

use Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;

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

    public function record(CouponEvaluation $evaluation, int $orderId, int $buyerId): void
    {
        $this->calls[] = [
            'evaluation' => $evaluation,
            'order'      => $orderId,
            'buyer'      => $buyerId,
        ];
    }
}
