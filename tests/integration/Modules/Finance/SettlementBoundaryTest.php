<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Common\Contracts\AuditWriterInterface;
use Modules\Finance\Application\Commands\RecordOrderSettlement;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\OrderSnapshotProvider;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F04 + F05 — the settlement lane's hardening over the REAL
 * migrated Finance + Order schema (SQLite 'tests' lane, the real
 * snapshot seam):
 *
 *   - F05: the audit write joins the ONE AtomicTransaction booking
 *     boundary — an audit-write failure (throwing writer) rolls the
 *     ledger append AND the lazily-created account rows back: NOTHING
 *     persists, never a settled ledger without its audit trail (the
 *     pre-batch audit-after-commit asymmetry vs the refund/payout
 *     lanes);
 *   - F04: an unsupported stored currency HOLDS fail-closed over the
 *     production seam — an auditable hold, zero account/ledger rows.
 *
 * @group Database
 *
 * @covers FIN-001 FIN-002 FIN-CP02/F04 FIN-CP02/F05
 */
final class SettlementBoundaryTest extends TestCase
{
    private const BUYER_ID  = 951;
    private const CREATOR_A = 952;
    private const CREATOR_B = 953;

    private static bool $modulesRegistered = false;

    private SpyAuditWriter $audit;

    private RecordOrderSettlement $command;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        DatabaseProvider::migrate();
        OrderTestDatabase::stageAll([self::BUYER_ID, self::CREATOR_A, self::CREATOR_B]);

        $this->audit   = new SpyAuditWriter();
        $this->command = new RecordOrderSettlement(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            DatabaseProvider::commissionRuleRepository(),
            DatabaseProvider::ledgerAccountRepository(),
            DatabaseProvider::ledgerTransactionRepository(),
            $this->audit,
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testAnAuditWriteFailureRollsBackTheWholeSettlementBoundary(): void
    {
        $orderId = $this->stagePaidOrder('FM-F05Bnd000000000001', [
            [self::CREATOR_A, 3000],
            [self::CREATOR_B, 2000],
        ]);

        $command = new RecordOrderSettlement(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            DatabaseProvider::commissionRuleRepository(),
            DatabaseProvider::ledgerAccountRepository(),
            DatabaseProvider::ledgerTransactionRepository(),
            new class () implements AuditWriterInterface {
                public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
                {
                    throw new \RuntimeException('audit lane failure (test double)');
                }
            },
            new FixedClock(),
        );

        try {
            $command->handle($orderId);
            self::fail('The audit failure must propagate out of the boundary (F05).');
        } catch (\RuntimeException $expected) {
            // F05: the failure is a RETRIED outcome (F02's propagation),
            // never a settled ledger without its audit trail.
        }

        // NOTHING persisted: the ledger append AND the lazily-created
        // account rows rolled back together with the audit row.
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults(), 'No settlement transaction persisted.');
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults(), 'No ledger entries persisted.');
        self::assertSame(0, (int) db()->table('ledger_accounts')->countAllResults(), 'The lazily-created creator/platform account rows rolled back with the boundary.');

        // The order itself is untouched by the failed projection.
        self::assertSame('paid', db()->table('orders')->select('status')->where('id', $orderId)->get()->getRowArray()['status']);
    }

    public function testAnUnsupportedStoredCurrencyHoldsFailClosedOverTheProductionSeam(): void
    {
        $orderId = $this->stagePaidOrder('FM-F04Bnd000000000001', [
            [self::CREATOR_A, 3000],
        ]);

        // A stored currency the canonical marketplace policy does not
        // support (the defense-in-depth seam F04 covers — upstream gates
        // it at PlaceOrder; the settlement lane never re-trusts it).
        db()->table('orders')->where('id', $orderId)->update(['currency' => 'EUR']);

        self::assertSame(0, $this->command->handle($orderId), 'An unsupported stored currency never settles over the production seam.');

        self::assertContains('finance.settlement_held_currency_invalid', $this->audit->actions(), 'The hold is an auditable outcome.');
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_accounts')->countAllResults(), 'No foreign-currency account bucket is minted.');
    }

    // ----------------------------------------------------------------
    // Fixture helpers (the reconciliation-oracle staging pattern)
    // ----------------------------------------------------------------

    /**
     * @param list<array{0: int, 1: int}> $items [creatorId, total_minor]
     */
    private function stagePaidOrder(string $orderNumber, array $items): int
    {
        $familyOne  = OrderTestDatabase::family('F04F05 Family One ' . $orderNumber);
        $productOne = OrderTestDatabase::product(self::CREATOR_A, $familyOne, 'f04f05-font-one-' . $orderNumber);
        $licenseOne = OrderTestDatabase::licenseOption($productOne, 1);

        $familyTwo  = OrderTestDatabase::family('F04F05 Family Two ' . $orderNumber);
        $productTwo = OrderTestDatabase::product(self::CREATOR_B, $familyTwo, 'f04f05-font-two-' . $orderNumber);
        $licenseTwo = OrderTestDatabase::licenseOption($productTwo, 1);

        $subtotal = array_sum(array_map(static fn (array $item): int => $item[1], $items));

        $orderId = OrderTestDatabase::order(self::BUYER_ID, $orderNumber, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => $subtotal,
            'discount_minor'  => 0,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'    => $subtotal,
            'paid_at'         => '2026-12-18 12:05:00',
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
