<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Order;

use Modules\Order\Application\Commands\MutateOrderStatus;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Enums\OrderStatus;
use Modules\Order\Domain\Events\OrderFulfilled;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\InMemoryOrderRepository;
use Tests\Support\Order\InMemoryOrderStatusHistoryRepository;
use Tests\Support\Order\SpyAuditWriter;
use Tests\Support\Order\SpyOutbox;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-COV-01 b, 2026-12-28): `order.fulfilled`
 * — a PRD §6.12 minimum event and the analytics funnel's 5th step — had NO
 * emission test anywhere (`OrderFulfilled` had 0 hits under tests/; the
 * coverage gate only saw the literal in MutateOrderStatus's source). This
 * lane drives the REAL command: paid → fulfilled appends exactly one
 * OrderFulfilled carrying the order and its buyer, and writes the audit row.
 *
 * @covers PM4-COV-01
 */
final class OrderFulfilledEmissionTest extends TestCase
{
    public function testMarkFulfilledAppendsTheOrderFulfilledEventCarryingTheBuyer(): void
    {
        $orders  = new InMemoryOrderRepository();
        $orderId = $orders->insert(
            Order::place('FM-EMIT-FULFILLED-0001', 42, 'USD', 2500, 0, 0, 0, 2500, 'emit-fulfilled-1', '2026-12-28 12:00:00'),
            [],
        );

        // License part 3 calls markFulfilled on a PAID order.
        self::assertTrue($orders->updateStatus($orderId, OrderStatus::PENDING_PAYMENT, OrderStatus::PAID, '2026-12-28 12:05:00'));

        $outbox = new SpyOutbox();
        $audit  = new SpyAuditWriter();

        (new MutateOrderStatus(
            $orders,
            new InMemoryOrderStatusHistoryRepository(),
            $outbox,
            $audit,
            new FixedClock(),
        ))->markFulfilled($orderId);

        self::assertSame('fulfilled', $orders->find($orderId)?->statusValue());

        self::assertCount(1, $outbox->events);
        self::assertInstanceOf(OrderFulfilled::class, $outbox->events[0]);
        self::assertSame('order.fulfilled', $outbox->events[0]->eventName());
        self::assertSame($orderId, $outbox->events[0]->aggregateId());
        self::assertSame(['order_id' => $orderId, 'buyer_id' => 42, 'status' => 'fulfilled'], $outbox->events[0]->payload());
        self::assertContains('order.fulfilled', $audit->actions());
    }
}
