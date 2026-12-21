<?php

declare(strict_types=1);

namespace Tests\Support\Promotion;

use Modules\Promotion\Application\Contracts\CartPromotionInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;

/**
 * Test double for the frozen CartPromotionInterface seam consumed by the
 * Checkout module: scripts one evaluation verdict per call (the coupon
 * happy path) or delegates the refusal (deeper lane assertion) — records
 * every (code, buyerId, subtotalMinor, templateIds) call for field-level
 * assertions.
 */
final class FakeCartPromotion implements CartPromotionInterface
{
    /** @var list<array{code: string, buyer: int, subtotal: int, templates: list<int>}> */
    public array $calls = [];

    /** @var list<CouponEvaluation> queued verdicts (consumed in call order) */
    private array $pending;

    /**
     * @param list<CouponEvaluation> $verdicts  evaluation results returned in call order
     * @param InvalidCoupon|null     $refusal   refusal thrown on every call instead
     */
    public function __construct(
        array $verdicts = [],
        private readonly InvalidCoupon|null $refusal = null,
    ) {
        $this->pending = array_values($verdicts);
    }

    public function evaluate(
        string $code,
        int $buyerId,
        int $subtotalMinor,
        array $licenseTemplateIds,
    ): CouponEvaluation {
        $this->calls[] = [
            'code'      => $code,
            'buyer'     => $buyerId,
            'subtotal'  => $subtotalMinor,
            'templates' => $licenseTemplateIds,
        ];

        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        if ($this->pending === []) {
            throw new \RuntimeException('FakeCartPromotion ran out of scripted verdicts.');
        }

        return array_shift($this->pending);
    }
}
