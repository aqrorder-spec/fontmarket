<?php

declare(strict_types=1);

namespace Modules\Order\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Order-owned column addition: `coupon_snapshot` on `orders` (PRD §6.10
 * acceptance: "disimpan dalam snapshot order" — every promo applied to a
 * purchase is stored in the order snapshot).
 *
 * TEXT NULL: JSON rules snapshot of the coupon AT CONFIRM TIME, written
 * once by the placement path alongside the immutable money block and
 * never updated afterwards (CHK-003 discipline — same posture as
 * `commission_config_snapshot`, which the Finance module fills at
 * settlement time). NULL = no coupon applied.
 *
 * @covers MKT-002 MKT-004 CHK-003
 */
final class AddCouponSnapshotToOrders extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('orders', [
            'coupon_snapshot' => [
                'type'  => 'TEXT',
                'null'  => true,
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('orders', 'coupon_snapshot');
    }
}
