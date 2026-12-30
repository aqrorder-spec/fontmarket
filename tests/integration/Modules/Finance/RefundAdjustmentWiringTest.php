<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Common\Events\EventDispatcher;
use Modules\Admin\Database\Migrations\CreateAuditLogs;
use Modules\Finance\Config\Services as FinanceServices;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use ReflectionProperty;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM6-REM-01 (PM-AUD-06 finding PM6-FIN-01, 2026-12-30): the SECOND
 * finance wiring lane — `finance.refund_processed` →
 * RefundAdjustmentSubscriber → RecordRefundAdjustment. Same acceptance
 * as SettlementWiringTest: with the production subscription removed the
 * lane is RED (the mutation probe re-run at GREEN).
 *
 * @covers PM6-FIN-01 FIN-002 P1-RF-01
 */
final class RefundAdjustmentWiringTest extends TestCase
{
    private const BUYER_ID  = 971;
    private const CREATOR_A = 972;
    private const CREATOR_B = 973;

    private static bool $modulesRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        DatabaseProvider::migrate();

        if (! Table::exists('audit_logs')) {
            (new CreateAuditLogs())->up();
        }

        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }

        OrderTestDatabase::stageAll([self::BUYER_ID, self::CREATOR_A, self::CREATOR_B]);
    }

    protected function tearDown(): void
    {
        Table::clear('outbox_events');
        Table::clear('notification_attempts');
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testTheRegisteredRefundWiringTurnsOneRefundOutboxRowIntoOneAdjustmentBooking(): void
    {
        $orderId = $this->stagePaidOrder('FM-PM6WIRE0000000002', [
            [self::CREATOR_A, 3000],
            [self::CREATOR_B, 2000],
        ]);

        $original  = service('eventDispatcher');
        $lane      = new EventDispatcher();
        $factories = new ReflectionProperty(FinanceServices::class, 'factories');
        $shared    = new ReflectionProperty(FinanceServices::class, 'shared');

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        \Config\Services::injectMock('eventDispatcher', $lane);

        try {
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            FinanceServices::register();

            self::assertSame($lane, service('eventDispatcher'), 'The wiring subscribed on THIS lane dispatcher.');

            $clock  = new FixedClock();
            $events = new OutboxEventRepository(db(), $clock);

            $events->insert(new \Modules\Notification\Domain\Entities\OutboxEvent(
                null,
                'OE-PM6-REFUND-1',
                'finance.refund_processed',
                (string) $orderId,
                $clock->nowString(),
                'Payment',
                1,
                [
                    'refund_ref'  => 'RF-PM6-WIRING-1',
                    'order_id'    => $orderId,
                    'amount_minor' => 1000,
                    'currency'    => 'USD',
                ],
            ));

            self::assertSame(1, (new OutboxProcessor($events, $lane, $clock))->process(10), 'The finance.refund_processed row dispatched to the REGISTERED refund adjustment subscriber.');

            $txn = db()->table('ledger_transactions')->where('refund_ref', 'RF-PM6-WIRING-1')->get()->getResultArray();

            self::assertCount(1, $txn, 'PM6-FIN-01: exactly ONE refund adjustment through the production wiring.');
            self::assertSame('refund_adjustment', $txn[0]['kind']);

            $entries = db()->table('ledger_entries')->where('ledger_transaction_id', $txn[0]['id'])->countAllResults();
            self::assertSame(4, (int) $entries, 'Two creators × (creator debit refund, platform credit refund mirror).');

            $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();
            self::assertNotNull($anchor, 'The cumulative allocation anchor landed through the wiring.');
            self::assertSame(1000, (int) $anchor['cumulative_buyer_refund_minor']);

            $audit = db()->table('audit_logs')->where('action', 'finance.refund_adjustment_recorded')->where('target_id', $txn[0]['id'])->countAllResults();
            self::assertSame(1, (int) $audit, 'The adjustment audit row landed through the real audit writer.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
        }
    }

    /**
     * @param list<array{0: int, 1: int}> $items [creatorId, total_minor]
     */
    private function stagePaidOrder(string $orderNumber, array $items): int
    {
        $familyOne  = OrderTestDatabase::family('PM6 Refund Wiring One ' . $orderNumber);
        $productOne = OrderTestDatabase::product(self::CREATOR_A, $familyOne, 'pm6-rwire-one-' . $orderNumber);
        $licenseOne = OrderTestDatabase::licenseOption($productOne, 1);

        $familyTwo  = OrderTestDatabase::family('PM6 Refund Wiring Two ' . $orderNumber);
        $productTwo = OrderTestDatabase::product(self::CREATOR_B, $familyTwo, 'pm6-rwire-two-' . $orderNumber);
        $licenseTwo = OrderTestDatabase::licenseOption($productTwo, 1);

        $subtotal = array_sum(array_map(static fn (array $item): int => $item[1], $items));

        $orderId = OrderTestDatabase::order(self::BUYER_ID, $orderNumber, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => $subtotal,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => $subtotal,
            'paid_at'        => '2026-12-30 09:00:00',
        ]);

        foreach ($items as [$creatorId, $itemTotal]) {
            $productId = $creatorId === self::CREATOR_A ? $productOne : $productTwo;
            $licenseId = $creatorId === self::CREATOR_A ? $licenseOne : $licenseTwo;

            OrderTestDatabase::item($orderId, $productId, $creatorId, $licenseId, [
                'unit_price_minor' => $itemTotal,
                'total_minor'      => $itemTotal,
                'fee_minor'        => 0,
                'discount_minor'   => 0,
            ]);
        }

        return $orderId;
    }
}
