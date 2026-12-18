<?php

declare(strict_types=1);

namespace Modules\Checkout\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Checkout module schema (CHK-001..004; PRD §6.5 "Checkout", §10.7 table
 * list; REA-MAP §4.5): one table — `checkout_sessions`, the buyer-scoped
 * payment-window anchor between the validated cart and the placed order.
 *
 * Fixed PLAN §3 migration order: timestamp 2026-12-18-0600 sits after users
 * (0001) and the catalog/cart tables, BEFORE the Order module's 0700 and
 * the Payment module's later tables.
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors sibling migrations):
 * BIGINT unsigned PKs; FKs default RESTRICT; utf8mb4 inherited from the
 * connection charset (no table attributes so the SQLite test lane stays
 * portable); status as plain VARCHAR validated by TransitionGuard (schema
 * stays CHECK-free per baseline); money as INT unsigned minor units +
 * CHAR(3) currency (ADR-0010); DATETIME timestamps.
 *
 * NEEDS_REVIEW (documented deviation): `order_id` CANNOT carry a physical
 * FK to `orders.id` — the orders table is created at 2026-12-18-0700,
 * AFTER this migration in the fixed order, so an FK here would fail the
 * migration run on both MySQL and SQLite. The logical reference is enforced
 * at the use-case level instead: order ids only ever come from the guarded
 * frozen PlaceOrder seam (Modules\Order\Application\Contracts\
 * PlaceOrderInterface), and expiry/abandonment flows never touch the order
 * side. A follow-up migration may add the physical constraint once orders
 * exists if the owner wants schema-level enforcement.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CreateCheckoutSessions extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'session_ref' => [
                // "CO-" + 22-char OpaqueId = 24 chars; headroom to 32 for
                // future reference schemes (server-generated only, opaque).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'buyer_id' => [
                // IDOR anchor: every read is buyer-scoped by this id.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'cart_snapshot' => [
                // JSON of the VALIDATED cart view at initiation (active
                // lines + server-summed totals; never client prices).
                'type' => 'TEXT',
            ],
            'currency' => [
                // ISO-4217 for every minor amount on this session.
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'subtotal_minor' => [
                // Sum(active line_total) at initiation (informational; the
                // authoritative purchase snapshot lives on the order).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'discount_minor' => [
                // Order-level discount share (0 default; DEC-010 TBD —
                // Promotion lands post-MVP).
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'fee_minor' => [
                // Platform fee share (0 default; DEC-010 TBD).
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'tax_minor' => [
                // Tax share (DEC-008: 0 default, TBD policy).
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'total_minor' => [
                // subtotal - discount + fee + tax at initiation.
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'status' => [
                // initiated|confirmed|completed|abandoned|failed
                // (machine enforced via Common\State\TransitionGuard).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'initiated',
            ],
            'idempotency_key' => [
                // CHK-004 double-submit guard: fresh OpaqueId per
                // initiation; passed to PlaceOrder as ITS idempotency key,
                // so a replayed confirm can never create a second order.
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'order_id' => [
                // Set at confirm; see the NEEDS_REVIEW note above — no
                // physical FK because orders lands later (0700) in the
                // fixed migration order.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'payment_attempt_ref' => [
                // Latest payment attempt reference issued by the Payment
                // module seam (display/trace only, never a secret).
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
            'expires_at' => [
                // Payment-window aligned TTL anchor (CheckoutRules::
                // SESSION_TTL_SECONDS; OrderRules TTL TBD — documented TBD).
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('session_ref');
        $this->forge->addUniqueKey('idempotency_key');
        $this->forge->addKey('buyer_id');
        $this->forge->addKey('status');
        $this->forge->addForeignKey('buyer_id', 'users', 'id');
        $this->forge->createTable('checkout_sessions');
    }

    public function down(): void
    {
        $this->forge->dropTable('checkout_sessions', true);
    }
}
