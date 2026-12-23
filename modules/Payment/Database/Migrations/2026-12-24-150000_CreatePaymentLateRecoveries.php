<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Late-payment recovery cases (F-02, financial P0 wave; plan §batch 2).
 *
 * The order/payment consistency protocol needs ONE durable landing row
 * for the outcome "the provider captured money AFTER the order became
 * ineligible (expired)": the settlement NEVER treats such a capture as
 * a normal successful payment (no order.paid, no payment.succeeded outbox
 * event, no finance settlement), it records the verified provider
 * transaction (reality) plus this recovery case, and the case is resolved
 * by the deterministic recovery workflow (spark payment:late-recovery —
 * refund where supported / manual-review disposition).
 *
 * Idempotency anchors (the repeated webhook/reconciliation constraint):
 *   UNIQUE (provider, provider_txn_id)  — the provider movement identity;
 *   UNIQUE (attempt_id)                 — one case per local attempt.
 *
 * Conventions mirror the sibling payment migrations: BIGINT unsigned PK,
 * FKs RESTRICT to the payment/order rows that carry the anomaly, money
 * as INT unsigned minor units + CHAR(3) currency, DATETIME timestamps,
 * status as plain VARCHAR validated in the domain (open -> resolved
 * one-way; no CHECK per baseline).
 *
 * @covers F-02
 */
final class CreatePaymentLateRecoveries extends Migration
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
            'order_id' => [
                // The ineligible (expired) order the capture landed against.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'attempt_id' => [
                // The payment attempt the capture belongs to (one case per
                // attempt — UNIQUE).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'provider' => [
                // Adapter identity of the captured movement.
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'provider_txn_id' => [
                // The provider's transaction id of the late capture (the
                // recovery/refund key together with the provider).
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'amount_minor' => [
                // The captured amount (minor units) recorded on the
                // verified transaction row — never the report alone.
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'status' => [
                // 'open' until an operator disposition closes it.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'open',
            ],
            'resolution_note' => [
                // Operator disposition free-text (nullable until resolved).
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'resolved_by' => [
                // Admin/actor user id that resolved the case (nullable).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'detected_at' => [
                // When the settlement lane detected the late capture.
                'type' => 'DATETIME',
            ],
            'resolved_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['provider', 'provider_txn_id']);
        $this->forge->addUniqueKey('attempt_id');
        $this->forge->addKey('status');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->addForeignKey('attempt_id', 'payment_attempts', 'id');
        $this->forge->createTable('payment_late_recoveries');
    }

    public function down(): void
    {
        // Order-table-safety parity with the module's other migrations:
        // drop only what THIS migration created.
        $this->forge->dropTable('payment_late_recoveries', false, true);
    }
}
