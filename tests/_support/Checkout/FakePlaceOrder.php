<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Order\Application\Contracts\PlaceOrderInterface;
use Modules\Order\Application\DTO\OrderCreationResult;
use Modules\Order\Application\DTO\PlaceOrderRequest;

/**
 * Test double for the FROZEN Order module placement seam consumed by
 * Checkout (PlaceOrderInterface — PRD §8.3 command contract): records
 * every placement request for field-level assertions and scripts the
 * creation results (fresh vs. REPLAYED — CHK-004 replay tolerance is a
 * Checkout behavior, so the fake must be able to play both).
 */
final class FakePlaceOrder implements PlaceOrderInterface
{
    /** @var list<PlaceOrderRequest> placement requests in call order */
    public array $requests = [];

    /**
     * @param bool    $replayed    replay flag reported for every placement
     *                              (scripted: fresh by default)
     * @param int|null $forcedOrderId fixed order id to report (defaults 501/502/...)
     */
    public function __construct(
        private readonly bool $replayed = false,
        private readonly ?int $forcedOrderId = null,
    ) {
    }

    private int $sequence = 501;

    public function place(PlaceOrderRequest $request): OrderCreationResult
    {
        $this->requests[] = $request;

        $orderId = $this->forcedOrderId ?? $this->sequence++;

        return new OrderCreationResult(
            $orderId,
            sprintf('FM-FakeOrder%010d', $orderId),
            'pending_payment',
            $this->replayed,
        );
    }
}
