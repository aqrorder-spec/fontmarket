<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Order;

use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Config\Services;
use Modules\Order\Application\Commands\PlaceOrder;
use Modules\Order\Application\DTO\OrderCreationResult;
use Modules\Order\Application\DTO\PlaceOrderItemRequest;
use Modules\Order\Application\DTO\PlaceOrderRequest;
use Modules\Order\Domain\Enums\OrderStatus;
use Modules\Order\Domain\Events\OrderCreated;
use Modules\Order\Domain\Exceptions\OrderTotalsMismatch;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\InMemoryOrderRepository;
use Tests\Support\Order\InMemoryOrderStatusHistoryRepository;
use Tests\Support\Order\SpyAuditWriter;
use Tests\Support\Order\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Order placement use case (PAY-001; CHK-003/CHK-004; invariants 3/4):
 * arithmetic re-validation rejects tampered payloads; idempotent replay
 * returns the ORIGINAL order (never a second one); the committed
 * snapshot stays immutable across replays; ownership is enforced
 * (actor must BE the buyer); the placement emits order.created through
 * the outbox and the audit row.
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class PlaceOrderTest extends TestCase
{
    private const BUYER = 7;

    private InMemoryOrderRepository $repository;

    private InMemoryOrderStatusHistoryRepository $histories;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private PlaceOrder $placeOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new InMemoryOrderRepository();
        $this->histories  = new InMemoryOrderStatusHistoryRepository();
        $this->outbox     = new SpyOutbox();
        $this->audit     = new SpyAuditWriter();
        $this->placeOrder = new PlaceOrder(
            $this->repository,
            $this->histories,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );

        // The frozen seam carries no ActorContext parameter: the ownership
        // check resolves the request-scoped actor via service('actorContext').
        Services::injectMock('actorContext', $this->actorContext(self::BUYER, ['buyer'], [
            Permissions::CHECKOUT_EXECUTE,
            Permissions::ORDERS_SELF_READ,
        ]));
    }

    protected function tearDown(): void
    {
        Services::resetSingle('actorContext');

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Arithmetic re-validation (invariant 4 — defense in depth)
    // ----------------------------------------------------------------

    public function testRejectsWrongOrderTotal(): void
    {
        $this->expectException(OrderTotalsMismatch::class);

        $this->placeOrder->place($this->request(['totalMinor' => 4499]));
    }

    public function testRejectsWrongLineTotal(): void
    {
        $items   = [$this->item(['totalMinor' => 2499])];
        $request = $this->request([], $items);

        $this->expectException(OrderTotalsMismatch::class);
        $this->placeOrder->place($request);
    }

    public function testRejectsSubtotalMismatch(): void
    {
        $this->expectException(OrderTotalsMismatch::class);

        // Line gross sums to 4500, declared subtotal lies about it.
        $this->placeOrder->place($this->request(['subtotalMinor' => 4000]));
    }

    public function testRejectsNegativeAmount(): void
    {
        $this->expectException(OrderTotalsMismatch::class);

        $this->placeOrder->place($this->request(['discountMinor' => -1]));
    }

    public function testRejectsEmptyItems(): void
    {
        $request = new PlaceOrderRequest(self::BUYER, 'chk-empty', 'USD', 0, 0, 0, 0, 0, []);

        $this->expectException(OrderTotalsMismatch::class);
        $this->placeOrder->place($request);
    }

    public function testRejectsInvalidCurrency(): void
    {
        $this->expectException(OrderTotalsMismatch::class);

        // Money::fromMinor floor rejects a non ISO-4217 currency shape.
        $this->placeOrder->place($this->request(['currency' => 'usd']));
    }

    // ----------------------------------------------------------------
    // Idempotency (CHK-004)
    // ----------------------------------------------------------------

    public function testReplaysTheOriginalOrderForTheSameKey(): void
    {
        $first = $this->placeOrder->place($this->request());
        $second = $this->placeOrder->place($this->request());

        self::assertFalse($first->replayed, 'First placement is a fresh creation.');
        self::assertTrue($second->replayed, 'Second placement replays the original (CHK-004).');
        self::assertSame($first->orderId, $second->orderId);
        self::assertSame($first->orderNumber, $second->orderNumber);
        self::assertSame($first->status, $second->status);

        self::assertSame(1, $this->repository->countByStatus(OrderStatus::PENDING_PAYMENT->value));
    }

    public function testReplayReflectsTheCurrentStatusOfTheOriginalOrder(): void
    {
        $created = $this->placeOrder->place($this->request());

        // Payment confirmation happens through the mutation seam (not here).
        $this->repository->updateStatus(
            $created->orderId,
            OrderStatus::PENDING_PAYMENT,
            OrderStatus::PAID,
            '2026-12-18 12:05:00',
        );

        $replay = $this->placeOrder->place($this->request());

        self::assertTrue($replay->replayed);
        self::assertSame(OrderStatus::PAID->value, $replay->status, 'Replay reports the ORIGINAL order\'s current status.');
        self::assertSame($created->orderId, $replay->orderId);
    }

    public function testSnapshotIsImmutableAcrossReplay(): void
    {
        $created = $this->placeOrder->place($this->request());

        $before = $this->repository->find($created->orderId)->toArray();

        $this->placeOrder->place($this->request());

        $after = $this->repository->find($created->orderId)->toArray();

        self::assertSame($before, $after, 'The committed snapshot never changes on replay (CHK-003).');
    }

    public function testDifferentKeysCreateDifferentOrders(): void
    {
        $first  = $this->placeOrder->place($this->request());
        $second = $this->placeOrder->place($this->request(['idempotencyKey' => 'chk-other']));

        self::assertNotSame($first->orderId, $second->orderId);
        self::assertNotSame($first->orderNumber, $second->orderNumber);
        self::assertSame(2, $this->repository->countByStatus(OrderStatus::PENDING_PAYMENT->value));
    }

    // ----------------------------------------------------------------
    // Ownership (frozen-seam discipline: buyerId === actor userId)
    // ----------------------------------------------------------------

    public function testRejectsPlacementForAnotherBuyer(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        // The actor is buyer 7; the payload claims buyer 9 — denied, never
        // trusted (admin placing for a buyer is not an MVP flow).
        $this->placeOrder->place($this->request(['buyerId' => 9]));
    }

    // ----------------------------------------------------------------
    // Emission + audit + initial history row
    // ----------------------------------------------------------------

    public function testPlacesTheOrderAndEmitsOrderCreated(): void
    {
        $result = $this->placeOrder->place($this->request());

        self::assertInstanceOf(OrderCreationResult::class, $result);
        self::assertFalse($result->replayed);
        self::assertSame(OrderStatus::PENDING_PAYMENT->value, $result->status);
        self::assertMatchesRegularExpression('/^FM-[0-9A-Za-z]{22}$/', $result->orderNumber);

        self::assertCount(1, $this->outbox->events);
        self::assertInstanceOf(OrderCreated::class, $this->outbox->events[0]);

        $event = $this->outbox->events[0];

        self::assertSame('order.created', $event->eventName());
        self::assertSame($result->orderId, $event->aggregateId());
        self::assertSame(
            [
                'order_id'   => $result->orderId,
                'buyer_id'   => self::BUYER,
                'status'     => 'pending_payment',
                'currency'   => 'USD',
                'total_minor' => 4500,
            ],
            $event->payload(),
        );
    }

    public function testPlacementIsAuditedWithoutSecrets(): void
    {
        $this->placeOrder->place($this->request());

        self::assertSame(['order.placed'], $this->audit->actions());

        $record = $this->audit->records[0];

        self::assertSame('order', $record['target_type']);
        self::assertSame('USD', $record['context']['currency']);
        self::assertSame(4500, $record['context']['total_minor']);
        self::assertSame(2, $record['context']['item_count']);
    }

    public function testInitialHistoryRowRecordsThePlacementTransition(): void
    {
        $result = $this->placeOrder->place($this->request());

        $history = $this->histories->listForOrder($result->orderId);

        self::assertCount(1, $history);
        self::assertNull($history[0]['from_status']);
        self::assertSame('pending_payment', $history[0]['to_status']);
        self::assertSame(self::BUYER, $history[0]['actor_id']);
        self::assertNull($history[0]['provider_reference']);
    }

    public function testItemsArePersistedWithThePlacement(): void
    {
        $result = $this->placeOrder->place($this->request());

        $items = $this->repository->listForOrder($result->orderId);

        self::assertCount(2, $items);
        self::assertSame(1, $items[0]['quantity']);
        self::assertSame(2, $items[1]['quantity']);
        self::assertSame(2500, $items[0]['total_minor']);
        self::assertSame(2000, $items[1]['total_minor']);
        self::assertStringContainsString('template_name', (string) $items[0]['license_snapshot']);
    }

    // ----------------------------------------------------------------
    // PM5-REM-01 (PM-AUD-05 PM5-PRO-02): the idempotent replay is
    // payload-aware — a replay that asks for a DIFFERENT order is refused
    // ----------------------------------------------------------------

    public function testAReplayCarryingADifferentTotalIsRefusedTyped(): void
    {
        // The first attempt carried a 450 discount (the coupon was applied).
        $this->placeOrder->place($this->request(['idempotencyKey' => 'chk-replay-diff', 'discountMinor' => 450, 'totalMinor' => 4050]));

        $this->expectException('Modules\Order\Domain\Exceptions\OrderIdempotencyConflict');

        // Same key, different money (the coupon was removed between the two
        // attempts): the replay must not hand back the discounted original.
        $this->placeOrder->place($this->request(['idempotencyKey' => 'chk-replay-diff']));
    }

    public function testAReplayForAnotherBuyersKeyIsRefusedTyped(): void
    {
        $this->placeOrder->place($this->request(['idempotencyKey' => 'chk-replay-buyer']));

        Services::injectMock('actorContext', $this->actorContext(99, ['buyer'], [
            Permissions::CHECKOUT_EXECUTE,
            Permissions::ORDERS_SELF_READ,
        ]));

        $this->expectException('Modules\Order\Domain\Exceptions\OrderIdempotencyConflict');

        $this->placeOrder->place($this->request(['idempotencyKey' => 'chk-replay-buyer', 'buyerId' => 99]));
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    /**
     * Consistent placement payload: two lines (2500 x1, 1000 x2) ->
     * subtotal 4500, total 4500.
     *
     * @param array<string, mixed> $orderOverrides
     * @param list<PlaceOrderItemRequest>|null $items
     */
    private function request(array $orderOverrides = [], ?array $items = null): PlaceOrderRequest
    {
        $defaults = [
            'buyerId'         => self::BUYER,
            'idempotencyKey'  => 'chk-123',
            'currency'        => 'USD',
            'subtotalMinor'   => 4500,
            'discountMinor'   => 0,
            'feeMinor'        => 0,
            'taxMinor'        => 0,
            'totalMinor'      => 4500,
            'items'           => $items ?? [$this->item(), $this->item([
                'productId'         => 2,
                'productSlug'       => 'second-font',
                'productDisplayName' => 'Second Font',
                'creatorId'         => 9,
                'creatorDisplayName' => 'Second Foundry',
                'licenseOptionId'   => 2,
                'unitPriceMinor'    => 1000,
                'totalMinor'        => 2000,
                'quantity'          => 2,
            ])],
        ];

        $merged = array_merge($defaults, $orderOverrides);

        return new PlaceOrderRequest(
            $merged['buyerId'],
            $merged['idempotencyKey'],
            $merged['currency'],
            $merged['subtotalMinor'],
            $merged['discountMinor'],
            $merged['feeMinor'],
            $merged['taxMinor'],
            $merged['totalMinor'],
            $merged['items'],
        );
    }

    /**
     * Consistent item line (unit 2500, qty 1, no fees).
     *
     * @param array<string, mixed> $overrides
     */
    private function item(array $overrides = []): PlaceOrderItemRequest
    {
        $defaults = [
            'productId'          => 1,
            'productSlug'        => 'first-font',
            'productDisplayName' => 'First Font',
            'creatorId'          => 9,
            'creatorDisplayName' => 'First Foundry',
            'licenseOptionId'    => 1,
            'licenseSnapshot'    => ['template_name' => 'Desktop License', 'version' => 1],
            'assetVersionId'     => null,
            'unitPriceMinor'     => 2500,
            'discountMinor'      => 0,
            'feeMinor'           => 0,
            'totalMinor'         => 2500,
            'quantity'           => 1,
        ];

        $merged = array_merge($defaults, $overrides);

        return new PlaceOrderItemRequest(
            $merged['productId'],
            $merged['productSlug'],
            $merged['productDisplayName'],
            $merged['creatorId'],
            $merged['creatorDisplayName'],
            $merged['licenseOptionId'],
            $merged['licenseSnapshot'],
            $merged['assetVersionId'],
            $merged['unitPriceMinor'],
            $merged['discountMinor'],
            $merged['feeMinor'],
            $merged['totalMinor'],
            $merged['quantity'],
        );
    }
}
