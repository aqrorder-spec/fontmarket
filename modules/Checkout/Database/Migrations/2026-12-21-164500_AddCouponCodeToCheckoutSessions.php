<?php

declare(strict_types=1);

namespace Modules\Checkout\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Promotion\Config\PromotionRules;

/**
 * Checkout-owned column addition: `coupon_code` on `checkout_sessions`
 * (PRD §6.10; the coupon-apply lane stores the buyer's typed-and-validated
 * code on the session; the money columns discount_minor/total_minor are
 * updated by the same apply/remove commands).
 *
 * NULL = no coupon attached. The confirm use case RE-EVALUATES the code
 * live (CHK-002 discipline: the initiation-time verdict is never
 * trusted), so the column is a pointer, never an authoritative price.
 *
 * @covers MKT-001 MKT-002 CHK-002
 */
final class AddCouponCodeToCheckoutSessions extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('checkout_sessions', [
            'coupon_code' => [
                'type'       => 'VARCHAR',
                'constraint' => PromotionRules::CODE_MAX_LENGTH,
                'null'       => true,
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('checkout_sessions', 'coupon_code');
    }
}
