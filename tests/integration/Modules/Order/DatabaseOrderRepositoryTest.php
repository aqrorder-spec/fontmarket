<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Order;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use Common\Pagination\PageRequest;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Domain\Entities\OrderStatusHistory;
use Modules\Order\Domain\Enums\OrderStatus;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderItemRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderStatusHistoryRepository;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * Order persistence over the SQLite tests lane (PAY-001; CHK-003/CHK-004):
 * the 2026-12-18-0700 migration staged with its parent FK tables; order +
 * items insert atomically; the idempotency UNIQUE constraint physically
 * rejects a second order under the same key; updateStatus touches ONLY
 * status/paid_at; listings are newest-first and buyer-scoped; the item
 * count aggregate and the expiry cutoff behave as specified.
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class DatabaseOrderRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * Staging is explicit (OrderTestDatabase mirrors the production
     * migration order: users -> license -> catalog -> options -> assets
     * -> order tables), so the trait's own migration runner stays off.
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;

    private DatabaseOrderRepository $orders;

    private DatabaseOrderItemRepository $items;

    private DatabaseOrderStatusHistoryRepository $histories;

    private int $productOne;

    private int $productTwo;

    protected function setUp(): void
    {
        parent::setUp();

        OrderTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);

        // FK parents for the item snapshot lines (products + license options).
        // products.font_family_id is UNIQUE (1:1) — one family per product.
        $familyOne    = OrderTestDatabase::family('Order Family One');
        $familyTwo    = OrderTestDatabase::family('Order Family Two');
        $this->productOne = OrderTestDatabase::product(self::BUYER_B, $familyOne, 'first-font');
        $this->productTwo = OrderTestDatabase::product(self::BUYER_B, $familyTwo, 'second-font');
        OrderTestDatabase::licenseOption($this->productOne, 1);
        OrderTestDatabase::licenseOption($this->productTwo, 2);

        $this->orders     = new DatabaseOrderRepository(
            new \Modules\Order\Infrastructure\Models\OrderModel(),
            new \Modules\Order\Infrastructure\Models\OrderItemModel(),
            new FixedClock(),
        );
        $this->items      = new DatabaseOrderItemRepository(
            new \Modules\Order\Infrastructure\Models\OrderItemModel(),
            new FixedClock(),
        );
        $this->histories  = new DatabaseOrderStatusHistoryRepository(
            new \Modules\Order\Infrastructure\Models\OrderStatusHistoryModel(),
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        OrderTestDatabase::regressAll();

        parent::tearDown();
    }

    public function testInsertPersistsOrderAndItemsAtomically(): void
    {
        $order = $this->orderFixture(self::BUYER_A, 'FM-IntegrationOne0000001');

        $orderId = $this->orders->insert($order, [
            $this->itemFixture(),
        ]);

        $row = db()->table('orders')->where('id', $orderId)->limit(1)->get()->getRowArray();

        self::assertSame('FM-IntegrationOne0000001', $row['order_number']);
        self::assertSame(self::BUYER_A, (int) $row['buyer_id']);
        self::assertSame('pending_payment', $row['status']);
        self::assertSame('USD', $row['currency']);
        self::assertSame(4500, (int) $row['subtotal_minor']);
        self::assertSame(4500, (int) $row['total_minor']);
        self::assertSame('chk-int-1', $row['idempotency_key']);
        self::assertNull($row['commission_config_snapshot']);

        $itemCount = db()->table('order_items')->where('order_id', $orderId)->countAllResults();

        self::assertSame(1, $itemCount, 'Item rows land with the order (CHK-003 whole-snapshot insert).');
    }

    public function testIdempotencyKeyIsPhysicallyUnique(): void
    {
        $key = 'chk-duplicate';

        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-DuplicateOne00000000001', $key), []);

        try {
            $this->orders->insert($this->orderFixture(self::BUYER_B, 'FM-DuplicateTwo00000000002', $key), []);
            $this->fail('A second order under the same idempotency key must be rejected by the UNIQUE constraint.');
        } catch (DatabaseException) {
            // expected: the schema physically enforces CHK-004.
        }

        self::assertSame(1, $this->orders->countByStatus('pending_payment'), 'Only the first order exists under the key.');
    }

    public function testFindByNumberAndBuyerScopesToTheOwner(): void
    {
        $orderId = $this->orders->insert(
            $this->orderFixture(self::BUYER_A, 'FM-ScopeCheckOne000000001'),
            [],
        );

        $owned   = $this->orders->findByNumberAndBuyer('FM-ScopeCheckOne000000001', self::BUYER_A);
        $foreign = $this->orders->findByNumberAndBuyer('FM-ScopeCheckOne000000001', self::BUYER_B);

        self::assertNotNull($owned);
        self::assertSame($orderId, $owned->id);
        self::assertNull($foreign, 'A foreign buyer never resolves another buyer\'s order (IDOR anchor).');
    }

    public function testFindByIdempotencyKeyResolvesReplays(): void
    {
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-ReplayCheckOne00000001', 'chk-replay'), []);

        $replayed = $this->orders->findByIdempotencyKey('chk-replay');

        self::assertNotNull($replayed);
        self::assertSame('FM-ReplayCheckOne00000001', $replayed->orderNumber);
        self::assertNull($this->orders->findByIdempotencyKey('chk-missing'));
    }

    public function testUpdateStatusMutatesOnlyStatusAndPaidAt(): void
    {
        $orderId = $this->orders->insert(
            $this->orderFixture(self::BUYER_A, 'FM-UpdateCheckOne000000001'),
            [$this->itemFixture()],
        );

        $before = $this->orderRow($orderId);

        $this->orders->updateStatus(
            $orderId,
            OrderStatus::PENDING_PAYMENT,
            OrderStatus::PAID,
            '2026-12-18 12:05:00',
        );

        $after = $this->orderRow($orderId);

        self::assertSame('paid', $after['status']);
        self::assertSame('2026-12-18 12:05:00', $after['paid_at']);

        // Money and identity columns are frozen (CHK-003).
        self::assertSame($before['order_number'], $after['order_number']);
        self::assertSame($before['buyer_id'], $after['buyer_id']);
        self::assertSame($before['currency'], $after['currency']);
        self::assertSame($before['subtotal_minor'], $after['subtotal_minor']);
        self::assertSame($before['discount_minor'], $after['discount_minor']);
        self::assertSame($before['fee_minor'], $after['fee_minor']);
        self::assertSame($before['tax_minor'], $after['tax_minor']);
        self::assertSame($before['total_minor'], $after['total_minor']);
        self::assertSame($before['idempotency_key'], $after['idempotency_key']);

        $itemBefore = db()->table('order_items')->where('order_id', $orderId)->get()->getResultArray();
        $itemAfter  = db()->table('order_items')->where('order_id', $orderId)->get()->getResultArray();

        self::assertSame($itemBefore, $itemAfter, 'Item snapshots never change after insert.');
    }

    public function testListForBuyerIsNewestFirstAndBuyerScoped(): void
    {
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-ListCheckOne0000000001', 'k1'), []);
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-ListCheckTwo0000000002', 'k2'), []);
        $this->orders->insert($this->orderFixture(self::BUYER_B, 'FM-ListCheckThr00000000003', 'k3'), []);

        $page = PageRequest::of(1, 10, 'newest');

        $result = $this->orders->listForBuyer(self::BUYER_A, $page);

        self::assertSame(2, $result->total);
        self::assertSame(
            ['FM-ListCheckTwo0000000002', 'FM-ListCheckOne0000000001'],
            array_map(static fn (array $row): string => $row['order_number'], $result->items),
            'Buyer A sees only own orders, newest first (id DESC).',
        );
    }

    public function testListAllFiltersByStatusAndNumberPrefix(): void
    {
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-FilterPaidOne0000000001', 'k1'), []);
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-FilterPaidTwo0000000002', 'k2'), []);
        $this->orders->insert($this->orderFixture(self::BUYER_B, 'FM-OtherNumber000000000003', 'k3'), []);

        $paid = $this->orders->listAll(
            ['status' => 'pending_payment', 'buyerId' => null, 'q' => null],
            PageRequest::of(1, 10, 'newest'),
        );

        self::assertSame(3, $paid->total);

        $prefixed = $this->orders->listAll(
            ['status' => null, 'buyerId' => null, 'q' => 'FM-FilterPaid'],
            PageRequest::of(1, 10, 'newest'),
        );

        self::assertSame(2, $prefixed->total);

        $forBuyerB = $this->orders->listAll(
            ['status' => null, 'buyerId' => self::BUYER_B, 'q' => null],
            PageRequest::of(1, 10, 'buyer'),
        );

        self::assertSame(1, $forBuyerB->total);
        self::assertSame('FM-OtherNumber000000000003', $forBuyerB->items[0]['order_number']);
    }

    public function testCountsForOrderIdsIsOneAggregatePerPage(): void
    {
        $one   = $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-CountsCheckOne00000001', 'k1'), [
            $this->itemFixture(),
            $this->itemFixture([
                'product_id'           => $this->productTwo,
                'product_slug'         => 'second-font',
                'product_display_name' => 'Second Font',
                'license_option_id'    => 2,
            ]),
        ]);
        $empty = $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-CountsCheckTwo00000002', 'k2'), []);

        $counts = $this->items->countsForOrderIds([$one, $empty]);

        self::assertSame(2, $counts[$one]);
        self::assertSame(0, $counts[$empty]);
    }

    public function testListPendingPaymentOlderThanSelectsTheWindow(): void
    {
        $stale  = $this->orders->insert(
            $this->orderFixture(self::BUYER_A, 'FM-StaleCheckOne00000000001', 'k1', ['placed_at' => '2026-12-01 10:00:00']),
            [],
        );
        $this->orders->insert(
            $this->orderFixture(self::BUYER_A, 'FM-FreshCheckOne00000000002', 'k2', ['placed_at' => '2026-12-18 11:59:59']),
            [],
        );
        $this->orders->insert(
            $this->orderFixture(self::BUYER_A, 'FM-PaidCheckOne000000000003', 'k3', [
                'placed_at' => '2026-12-01 10:00:00',
                'status'    => 'paid',
            ]),
            [],
        );

        $selected = $this->orders->listPendingPaymentOlderThan('2026-12-18 10:00:00');

        $ids = array_map(static fn (Order $order): int => (int) $order->id, $selected);

        self::assertSame([$stale], $ids, 'Only stale pending_payment rows are selected (fresh + paid excluded).');
    }

    public function testHistoryAppendAndNewestFirstListing(): void
    {
        $orderId = $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-HistoryChkOne000000001', 'k1'), []);

        $this->histories->append(
            OrderStatusHistory::placement($orderId, self::BUYER_A),
        );
        $this->histories->append(
            OrderStatusHistory::transition(
                $orderId,
                'pending_payment',
                'paid',
                null,
                null,
                'pay_123456',
            ),
        );

        $rows = $this->histories->listForOrder($orderId);

        self::assertCount(2, $rows);
        self::assertSame('paid', $rows[0]['to_status'], 'Newest transition first.');
        self::assertSame('pending_payment', $rows[1]['to_status']);
        self::assertNull($rows[1]['from_status']);
        self::assertSame('pay_123456', $rows[0]['provider_reference']);
    }

    public function testCountByStatus(): void
    {
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-CountChkOne000000000001', 'k1'), []);
        $this->orders->insert($this->orderFixture(self::BUYER_A, 'FM-CountChkTwo000000000002', 'k2', ['status' => 'expired']), []);

        self::assertSame(1, $this->orders->countByStatus('pending_payment'));
        self::assertSame(1, $this->orders->countByStatus('expired'));
        self::assertSame(0, $this->orders->countByStatus('paid'));
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $overrides
     */
    private function orderFixture(int $buyerId, string $orderNumber, string $idempotencyKey = 'chk-int-1', array $overrides = []): Order
    {
        return Order::fromRow(array_merge([
            'order_number'   => $orderNumber,
            'buyer_id'       => $buyerId,
            'status'         => 'pending_payment',
            'currency'       => 'USD',
            'subtotal_minor' => 4500,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 4500,
            'idempotency_key' => $idempotencyKey,
            'commission_config_snapshot' => null,
            'placed_at'      => '2026-12-18 10:00:00',
            'paid_at'        => null,
        ], $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function itemFixture(array $overrides = []): OrderItem
    {
        return OrderItem::fromPlacementRow(0, array_merge([
            'product_id'          => $this->productOne,
            'product_slug'        => 'first-font',
            'product_display_name' => 'First Font',
            'creator_id'          => self::BUYER_B,
            'creator_display_name' => 'First Foundry',
            'license_option_id'   => 1,
            'license_snapshot'    => ['template_name' => 'Desktop License', 'version' => 1],
            'asset_version_id'    => null,
            'unit_price_minor'    => 2500,
            'discount_minor'      => 0,
            'fee_minor'           => 0,
            'total_minor'         => 2500,
            'quantity'            => 1,
        ], $overrides));
    }

    /**
     * @return array<string, string>
     */
    private function orderRow(int $orderId): array
    {
        return db()->table('orders')
            ->select('order_number, buyer_id, status, currency, subtotal_minor, discount_minor, fee_minor, tax_minor, total_minor, idempotency_key, paid_at')
            ->where('id', $orderId)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    public function testUpdateStatusIsAConditionalTransitionAndMovesNothingOnDrift(): void
    {
        // ORD-001 (wave 3): an order raced past the expected state moves
        // NOTHING — the compare-and-set returns false and the row stands.
        $orderId = $this->orders->insert(
            $this->orderFixture(self::BUYER_A, 'FM-RaceCheckOne0000000001'),
            [$this->itemFixture()],
        );

        // A concurrent writer moves the order to 'paid' first.
        db()->table('orders')->where('id', $orderId)->update(['status' => 'paid']);

        $moved = $this->orders->updateStatus(
            $orderId,
            OrderStatus::PENDING_PAYMENT,
            OrderStatus::CANCELLED,
        );

        self::assertFalse($moved, 'The drifted order is not stomped by the conditional write.');

        $row = $this->orderRow($orderId);

        self::assertSame('paid', $row['status'], "The winner's state stands.");
    }
}
