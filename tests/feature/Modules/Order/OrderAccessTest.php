<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Order;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Pagination\PageRequest;
use Modules\Order\Application\DTO\OrderDetail;
use Modules\Order\Application\DTO\OrderSummary;
use Modules\Order\Application\Queries\OrderQuery;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderItemRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderStatusHistoryRepository;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * Account orders access control (PAY-001; CHK-003): the /account/orders
 * area requires a session; a buyer never sees another buyer's orders —
 * the buyer-scoped query returns null/empty for foreign order numbers,
 * which the controller renders as 404 (no data leak, IDOR discipline).
 *
 * @covers PAY-001 CHK-003
 */
final class OrderAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Tables are staged explicitly (OrderTestDatabase mirrors the
     * production migration order incl. the FK parents).
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;

    private const ORDER_NUMBER = 'FM-IdorCheckOne0000000001';

    private OrderQuery $orderQuery;

    protected function setUp(): void
    {
        parent::setUp();

        OrderTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);

        $this->orderQuery = new OrderQuery(
            new DatabaseOrderRepository(
                new \Modules\Order\Infrastructure\Models\OrderModel(),
                new \Modules\Order\Infrastructure\Models\OrderItemModel(),
                new FixedClock(),
            ),
            new DatabaseOrderItemRepository(
                new \Modules\Order\Infrastructure\Models\OrderItemModel(),
                new FixedClock(),
            ),
            new DatabaseOrderStatusHistoryRepository(
                new \Modules\Order\Infrastructure\Models\OrderStatusHistoryModel(),
                new FixedClock(),
            ),
        );

        // FK parents for the item snapshot lines (products by the creator,
        // a license option each).
        // products.font_family_id is UNIQUE (1 product wraps 1 family) —
        // stage one family per product.
        $familyOne  = OrderTestDatabase::family('Idor Family One');
        $familyTwo  = OrderTestDatabase::family('Idor Family Two');
        $productOne = OrderTestDatabase::product(self::BUYER_B, $familyOne, 'first-font');
        $productTwo = OrderTestDatabase::product(self::BUYER_B, $familyTwo, 'second-font');
        OrderTestDatabase::licenseOption($productOne, 1);
        OrderTestDatabase::licenseOption($productTwo, 2);

        // Buyer A owns one order with two item lines + placement history.
        $orderId = OrderTestDatabase::order(self::BUYER_A, self::ORDER_NUMBER, [
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
        ]);

        OrderTestDatabase::item($orderId, $productOne, self::BUYER_B, 1, [
            'total_minor'      => 2500,
            'unit_price_minor' => 2500,
        ]);
        OrderTestDatabase::item($orderId, $productTwo, self::BUYER_B, 2, [
            'product_slug'         => 'second-font',
            'product_display_name' => 'Second Font',
            'unit_price_minor'     => 1000,
            'total_minor'          => 2000,
        ]);

        OrderTestDatabase::history($orderId, null, 'pending_payment');
    }

    protected function tearDown(): void
    {
        OrderTestDatabase::regressAll();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Session gate (AUTH-004: /account/orders behind the session filter)
    // ----------------------------------------------------------------

    public function testGuestIsRedirectedToLogin(): void
    {
        $result = $this->get('account/orders');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString(
            'login',
            (string) $result->getRedirectUrl(),
            'The session filter pushes unauthenticated visitors to the login entry.',
        );
    }

    // ----------------------------------------------------------------
    // IDOR negatives (buyer B must never reach buyer A's order)
    // ----------------------------------------------------------------

    public function testForeignBuyerGetsNoDetailForAnotherBuyersOrder(): void
    {
        // The controller path for this lookup renders 404 when null.
        $detail = $this->orderQuery->findForBuyerByNumber(self::BUYER_B, self::ORDER_NUMBER);

        self::assertNull($detail, 'Buyer B must not resolve buyer A\'s order number (404 at the controller).');
    }

    public function testForeignBuyerSeesNoForeignOrdersInTheListing(): void
    {
        $page = $this->orderQuery->listForBuyer(self::BUYER_B, PageRequest::of(1, 10, 'newest'));

        self::assertSame(0, $page->total);
        self::assertSame([], $page->items);
    }

    // ----------------------------------------------------------------
    // Owner positives
    // ----------------------------------------------------------------

    public function testOwnerResolvesTheirOwnDetailWithItemsAndHistory(): void
    {
        $detail = $this->orderQuery->findForBuyerByNumber(self::BUYER_A, self::ORDER_NUMBER);

        self::assertInstanceOf(OrderDetail::class, $detail);
        self::assertSame(self::ORDER_NUMBER, $detail->orderNumber);
        self::assertSame(self::BUYER_A, $detail->buyerId);
        self::assertSame('pending_payment', $detail->status);
        self::assertCount(2, $detail->items);
        self::assertCount(1, $detail->statusHistory);

        // The frozen row carries license_snapshot as the raw JSON
        // string (CHK-003) — decode before keying into it.
        $snapshot = json_decode((string) $detail->items[0]['license_snapshot'], true);

        self::assertSame('Desktop License', $snapshot['template_name'], 'The decoded license snapshot travels with the item row (CHK-003).');
    }

    public function testOwnerListingShowsTheOrderWithBatchedItemCount(): void
    {
        $page = $this->orderQuery->listForBuyer(self::BUYER_A, PageRequest::of(1, 10, 'newest'));

        self::assertSame(1, $page->total);
        self::assertCount(1, $page->items);

        $summary = $page->items[0];

        self::assertInstanceOf(OrderSummary::class, $summary);
        self::assertSame(self::ORDER_NUMBER, $summary->orderNumber);
        self::assertSame(2, $summary->itemCount, 'Item counts resolve through the aggregate read, not per-row queries.');
        self::assertSame(4500, $summary->totalMinor);
    }
}
