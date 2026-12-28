<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Order;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Services;
use Modules\Order\Application\Commands\PlaceOrder;
use Modules\Order\Application\DTO\OrderCreationResult;
use Modules\Order\Application\DTO\PlaceOrderItemRequest;
use Modules\Order\Application\DTO\PlaceOrderRequest;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Order\Domain\Enums\OrderStatus;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\InMemoryOrderRepository;
use Tests\Support\Order\InMemoryOrderStatusHistoryRepository;
use Tests\Support\Order\SpyAuditWriter;
use Tests\Support\Order\SpyOutbox;
use Tests\Support\TestCase;

/**
 * PM1-ORD-01 remediation lane (PM-AUD-01 finding, 2026-12-28): the
 * placement idempotency check is check-then-insert — two concurrent
 * confirms that both miss the pre-check both INSERT, and the loser dies
 * on UNIQUE(idempotency_key) with a RAW database exception instead of
 * the graceful replay the situation deserves.
 *
 * This lane simulates the LOSING writer's exact interleaving at the
 * repository seam (the house "stale read double" pattern — the
 * HoldingWebhookEventRepository precedent): the pre-check reads STALE
 * null while a committed winner row exists; the insert then dies with a
 * driver-shaped duplicate-key violation. The placement command must
 * TRANSLATE that violation (Common\Persistence\UniqueKeyViolation) into
 * the SAME replay read the pre-check would have produced — never an
 * unbounded exception. Non-duplicate failures and
 * duplicate-with-no-replayable-row still propagate unchanged
 * (fail-closed, the classifier's own verify-after-catch discipline).
 *
 * RED against the 2026-12-28 baseline: the raw DatabaseException
 * propagates out of place() — that failure IS the finding.
 *
 * @covers PM1-ORD-01
 */
final class PlaceOrderDuplicateKeyTranslationTest extends TestCase
{
    private const BUYER = 7;

    private const KEY = 'chk-race-77';

    private const BUYER_ID = 7;

    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('actorContext', $this->actorContext(self::BUYER, ['buyer'], []));
    }

    protected function tearDown(): void
    {
        Services::resetSingle('actorContext');

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The losing writer's interleaving (the remediation's target)
    // ----------------------------------------------------------------

    public function testDuplicateKeyOnThePlacementInsertTranslatesToTheGracefulReplay(): void
    {
        $repository = new RacingOrderRepository(self::KEY, true);

        $result = $this->placeOrder($repository)->place($this->request());

        self::assertInstanceOf(OrderCreationResult::class, $result);
        self::assertTrue($result->replayed, 'The loser of the placement race replays the winner\'s order.');
        self::assertSame($repository->winnerOrderId(), $result->orderId);
        self::assertSame($repository->winnerOrderNumber(), $result->orderNumber);
        self::assertSame(OrderStatus::PENDING_PAYMENT->value, $result->status);
    }

    // ----------------------------------------------------------------
    // Fail-closed control arms (belt: correct on BOTH old and new code)
    // ----------------------------------------------------------------

    public function testNonDuplicateFailuresStillPropagateUnchanged(): void
    {
        $repository = new RacingOrderRepository(self::KEY, true);
        $repository->throwOnInsert = 'SQLite FOREIGN KEY constraint failed';

        $this->expectException(DatabaseException::class);

        $this->placeOrder($repository)->place($this->request());
    }

    public function testDuplicateKeyWithoutAReplayableRowPropagates(): void
    {
        // A duplicate-shaped violation whose key resolves to NO order row
        // (e.g. an order_number collision, not our idempotency race) must
        // NOT be silently swallowed — the classifier's discipline: a hit
        // is only the SIGNAL; the row must be verified afterwards.
        $repository = new RacingOrderRepository(self::KEY, false);

        $this->expectException(DatabaseException::class);

        $this->placeOrder($repository)->place($this->request());
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function placeOrder(OrderRepositoryInterface $orders): PlaceOrder
    {
        return new PlaceOrder(
            $orders,
            new InMemoryOrderStatusHistoryRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
    }

    private function request(): PlaceOrderRequest
    {
        return new PlaceOrderRequest(
            self::BUYER,
            self::KEY,
            'USD',
            2500,
            0,
            0,
            0,
            2500,
            [new PlaceOrderItemRequest(
                1,
                'raced-font',
                'Raced Font',
                9,
                'Raced Foundry',
                1,
                ['template_name' => 'Desktop License', 'version' => 1],
                null,
                2500,
                0,
                0,
                2500,
                1,
            )],
        );
    }
}

/**
 * Stale-read racing double (test infrastructure only): pre-seeds a
 * COMMITTED winner order under the raced key; the FIRST idempotency read
 * deliberately answers STALE null (the loser's race window); the insert
 * throws the driver-shaped duplicate-key violation the real UNIQUE
 * constraint fires. Non-duplicate shapes are scriptable via
 * $throwOnInsert; $winnerCommitted = false models a duplicate signal
 * with no replayable row.
 */
final class RacingOrderRepository implements OrderRepositoryInterface
{
    /** The raced buyer (mirrors the test class's BUYER — the double's own scope). */
    private const BUYER_ID = 7;

    private InMemoryOrderRepository $inner;

    private bool $staleWindowOpen = true;

    private int $winnerId;

    private string $winnerNumber;

    /** Scripted non-duplicate insert failure message (null = duplicate-key shape). */
    public ?string $throwOnInsert = null;

    public function __construct(private readonly string $key, public bool $winnerCommitted)
    {
        $this->inner = new InMemoryOrderRepository();

        $this->winnerId     = 0;
        $this->winnerNumber = 'FM-DUP-000000000000001';

        if ($this->winnerCommitted) {
            $winner = Order::place(
                $this->winnerNumber,
                self::BUYER_ID,
                'USD',
                2500,
                0,
                0,
                0,
                2500,
                $this->key,
                '2026-12-28 12:00:00',
                null,
            );

            $this->winnerId = $this->inner->insert($winner, [
                OrderItem::fromPlacementRow(0, [
                    'product_id'           => 1,
                    'product_slug'         => 'raced-font',
                    'product_display_name' => 'Raced Font',
                    'creator_id'           => 9,
                    'creator_display_name' => 'Raced Foundry',
                    'license_option_id'    => 1,
                    'license_snapshot'     => ['template_name' => 'Desktop License', 'version' => 1],
                    'asset_version_id'     => null,
                    'unit_price_minor'     => 2500,
                    'discount_minor'       => 0,
                    'fee_minor'            => 0,
                    'total_minor'          => 2500,
                    'quantity'             => 1,
                ]),
            ]);
        }
    }

    public function winnerOrderId(): int
    {
        return $this->winnerId;
    }

    public function winnerOrderNumber(): string
    {
        return $this->winnerNumber;
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?Order
    {
        if ($this->staleWindowOpen) {
            // The losing writer's race window: the winner committed, but
            // this read still answers the pre-race null.
            $this->staleWindowOpen = false;

            return null;
        }

        return $this->inner->findByIdempotencyKey($idempotencyKey);
    }

    public function insert(Order $order, array $items): int
    {
        throw new DatabaseException(
            $this->throwOnInsert ?? 'SQLite UNIQUE constraint failed: orders.idempotency_key',
        );
    }

    public function find(int $orderId): ?Order
    {
        return $this->inner->find($orderId);
    }

    public function findByNumber(string $orderNumber): ?Order
    {
        return $this->inner->findByNumber($orderNumber);
    }

    public function findByNumberAndBuyer(string $orderNumber, int $buyerId): ?Order
    {
        return $this->inner->findByNumberAndBuyer($orderNumber, $buyerId);
    }

    public function updateStatus(int $orderId, OrderStatus $expectedFrom, OrderStatus $to, ?string $paidAt = null): bool
    {
        return $this->inner->updateStatus($orderId, $expectedFrom, $to, $paidAt);
    }

    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        return $this->inner->listForBuyer($buyerId, $page);
    }

    public function listAll(array $filters, PageRequest $page): PageResult
    {
        return $this->inner->listAll($filters, $page);
    }

    public function listPendingPaymentOlderThan(string $cutoffDatetime): array
    {
        return $this->inner->listPendingPaymentOlderThan($cutoffDatetime);
    }

    public function countByStatus(string $status): int
    {
        return $this->inner->countByStatus($status);
    }
}
