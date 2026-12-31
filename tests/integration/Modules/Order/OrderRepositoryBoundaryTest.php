<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Order;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Infrastructure\Models\OrderItemModel;
use Modules\Order\Infrastructure\Models\OrderModel;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderRepository;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * PM-RIDER-02 (ledger-sweep A1, the PM3-CAT-08 class): the order
 * placement boundary — the order row and its item snapshot lines share
 * ONE boundary; a FAILING item insert must roll the order row back.
 *
 * The failure is injected through the schema's own FK discipline (the
 * tests lane runs with PRAGMA foreign_keys = ON): the item line names a
 * product_id that does not exist, so the order INSERT lands inside the
 * boundary and the item INSERT dies on the constraint — the repository's
 * boundary must roll the order row back (a physical rollback over the
 * tests database, the ADM-01/CRE-03 failure-injection recipe).
 *
 * Regression pin across the AtomicTransaction conversion of
 * DatabaseOrderRepository::insert(): the thrown-failure rollback held
 * before (the manual catch) and must hold identically after the effects
 * run inside `AtomicTransaction::run`.
 *
 * @covers PM-RIDER-02 A1 / PM3-CAT-08
 */
final class OrderRepositoryBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        OrderTestDatabase::stageAll([7, 9]);
    }

    protected function tearDown(): void
    {
        OrderTestDatabase::regressAll();

        parent::tearDown();
    }

    public function testAFailingItemInsertRollsTheOrderRowBack(): void
    {
        $orders = new DatabaseOrderRepository(
            new OrderModel(),
            new OrderItemModel(),
            new FixedClock(),
        );

        $order = Order::fromRow([
            'order_number'   => 'FM-BoundaryRollback001',
            'buyer_id'       => 7,
            'status'         => 'pending_payment',
            'currency'       => 'USD',
            'subtotal_minor' => 2500,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 2500,
            'idempotency_key' => 'pm-rider-02-boundary-1',
            'commission_config_snapshot' => null,
            'placed_at'      => '2027-01-01 00:00:00',
            'paid_at'        => null,
        ]);

        $item = OrderItem::fromPlacementRow(0, [
            // A product_id that exists NOWHERE: the item insert dies on the
            // order_items FK AFTER the order row landed inside the boundary.
            'product_id'          => 999_999,
            'product_slug'        => 'boundary-ghost-font',
            'product_display_name' => 'Boundary Ghost Font',
            'creator_id'          => 9,
            'creator_display_name' => 'Ghost Foundry',
            'license_option_id'   => 1,
            'license_snapshot'    => ['template_name' => 'Desktop License', 'version' => 1],
            'asset_version_id'    => null,
            'unit_price_minor'    => 2500,
            'discount_minor'      => 0,
            'fee_minor'           => 0,
            'total_minor'         => 2500,
            'quantity'            => 1,
        ]);

        try {
            $orders->insert($order, [$item]);
            self::fail('The failing item insert must roll the order row back.');
        } catch (DatabaseException $failure) {
            self::assertStringContainsString('constraint', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('orders')->where('idempotency_key', 'pm-rider-02-boundary-1')->countAllResults(),
            'PM3-CAT-08: no order row lands when its item insert cannot.',
        );
        self::assertSame(
            0,
            db()->table('order_items')->where('product_id', 999_999)->countAllResults(),
            'PM3-CAT-08: the failing item line leaves nothing behind.',
        );
    }
}
