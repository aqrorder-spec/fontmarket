<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Refund retry & recovery metadata (P1-RF-02 follow-up — retry &
 * recovery; docs/plans/2026-12-24-financial-p1-refund-retry-recovery.md).
 *
 * Two additive changes, both reversible:
 *
 *   refunds — operational retry/lease metadata columns (WP-7):
 *     first_provider_request_at  DATETIME NULL — the provider
 *       idempotency-key retention window anchor, set ONCE with the
 *       reservation BEFORE the first outbound call (committed by
 *       ProcessRefund's F-04 boundary), NEVER reset on retry. Legacy
 *       OPEN rows (requested|approved) are backfilled from created_at —
 *       the earliest possible request timestamp — NEVER from "now":
 *       backfilling now would RENEW a provider retention window that may
 *       already have lapsed (spec §3.3). Terminal legacy rows keep NULL
 *       (no retry/recovery lane ever reads them).
 *     retry_attempts INT UNSIGNED NOT NULL DEFAULT 0,
 *     last_attempt_at DATETIME NULL,
 *     retry_lease_token VARCHAR(64) NULL,
 *     retry_lease_expires_at DATETIME NULL — the single-worker claim
 *       (fencing token + bounded expiry; survives process death,
 *       reclaimable after expiry with a FRESH token).
 *
 *   refund_recovery_cases — the durable manual-reconciliation ledger
 *   (WP-3): one OPEN case per operation (UNIQUE refund_id) carrying ONLY
 *   safe references (refundRef, payment transaction id, provider,
 *   capture id, amount, currency, reason code); resolution is a one-way
 *   guarded mutation capturing the operator id + disposition + evidence
 *   reference + resolved_at. Conventions mirror the sibling payment
 *   migrations: BIGINT unsigned PK, FKs RESTRICT (users.id is the Shield
 *   INT(11) UNSIGNED shape — resolved_by matches it exactly), money as
 *   INT unsigned minor units + CHAR(3) currency, DATETIME timestamps,
 *   status as plain VARCHAR validated in the domain.
 *
 * No destructive rewrite: no existing payment/refund history changes
 * shape; the new columns are NULL/default-carried additions and the new
 * table is append-only.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundRetryRecoveryMetadata extends Migration
{
    public function up(): void
    {
        // (1) Operational retry/lease metadata on the reservation row —
        // one addColumn per column (the repo's cross-driver precedent:
        // the Finance idempotency-anchor migration's shape).
        $this->forge->addColumn('refunds', [
            'first_provider_request_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addColumn('refunds', [
            'retry_attempts' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
        ]);

        $this->forge->addColumn('refunds', [
            'last_attempt_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addColumn('refunds', [
            'retry_lease_token' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
        ]);

        $this->forge->addColumn('refunds', [
            'retry_lease_expires_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        // (2) Conservative legacy backfill: OPEN rows inherit created_at
        // as the earliest possible first-request timestamp (a window
        // measured from created_at can only be SHORTER than the true
        // provider window — the safe direction; never "now").
        $this->db->query(
            'UPDATE ' . $this->db->DBPrefix . 'refunds'
            . ' SET first_provider_request_at = created_at'
            . ' WHERE status IN (' . "'requested', 'approved')"
            . ' AND first_provider_request_at IS NULL',
        );

        // (3) The manual-reconciliation ledger.
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'refund_id' => [
                // The reservation the case recovers (one case per
                // operation — UNIQUE).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'refund_ref' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'payment_transaction_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'provider' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'provider_capture_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'amount_minor' => [
                'type'     => 'INT',
                'constraint' => 10,
                'unsigned' => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'reason_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'status' => [
                // 'open' until the separately authorized resolution.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'open',
            ],
            'resolution' => [
                // 'processed' | 'rejected' once resolved.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'evidence_ref' => [
                // Operator's evidence reference (opaque, ≤191 chars).
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'resolved_by' => [
                // Admin/actor user id (Shield users.id INT(11) UNSIGNED
                // shape — FK type-audited).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
            'resolved_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('refund_id');
        $this->forge->addKey('status');
        $this->forge->addKey('payment_transaction_id');
        $this->forge->addForeignKey('refund_id', 'refunds', 'id');
        $this->forge->addForeignKey('payment_transaction_id', 'payment_transactions', 'id');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->addForeignKey('resolved_by', 'users', 'id');
        $this->forge->createTable('refund_recovery_cases');
    }

    public function down(): void
    {
        // Reverse order: the recovery table first (it FKs refunds), then
        // the metadata columns (one at a time — the cross-driver-safe
        // drop the RefundProviderNamespacing migration established).
        $this->forge->dropTable('refund_recovery_cases', true);

        foreach ([
            'retry_lease_expires_at',
            'retry_lease_token',
            'last_attempt_at',
            'retry_attempts',
            'first_provider_request_at',
        ] as $column) {
            $this->forge->dropColumn('refunds', $column);
        }
    }
}
