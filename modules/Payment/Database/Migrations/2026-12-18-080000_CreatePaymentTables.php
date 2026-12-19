<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Payment module schema (PAY-001..PAY-007; PRD §10.7 table list; REA-MAP
 * §4.6). One migration, four tables (fixed prefix 2026-12-18-0800 per
 * PLAN.md §3 migration order — lands after the Order tables 0700 whose
 * rows every payment-side FK references):
 *
 *   payment_attempts       — one row per initiation attempt against an
 *                            order (PRD §6.6: attempt != transaction);
 *                            UNIQUE idempotency_key (replay returns the
 *                            same attempt) + attempt_ref 'PA-<OpaqueId>'
 *   payment_transactions    — provider-confirmed money movements;
 *                            status machine pending -> verified|failed
 *   payment_webhook_events  — raw-but-REDUCED webhook record (PAY-005);
 *                            UNIQUE provider_event_id is invariant 6's
 *                            idempotency anchor (PAY-004)
 *   refunds                 — refund state, separate from the original
 *                            transaction (PAY-007: a refund NEVER deletes
 *                            or rewrites the original movement)
 *
 * Conventions (mirrors the sibling migrations; CONVENTIONS.md + PRD
 * §10.6): BIGINT unsigned PKs; FKs default RESTRICT to orders/users;
 * no table attributes (SQLite test lane stays portable); statuses as
 * plain VARCHAR validated by TransitionGuard in the domain enums
 * (schema stays CHECK-free per baseline); money as INT unsigned minor
 * units + CHAR(3) currency on every record (ADR-0010); DATETIME
 * timestamps.
 *
 * Payment statuses are a SEPARATE machine from order statuses (PRD
 * §6.6) — no FK or CHECK couples the two vocabularies; the application
 * layer drives both through the frozen Order seam.
 *
 * @covers PAY-001 PAY-002 PAY-003 PAY-004 PAY-005 PAY-006 PAY-007
 */
final class CreatePaymentTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // payment_attempts (PAY-001/PAY-002; PRD §10.7)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'attempt_ref' => [
                // "PA-" + 22-char OpaqueId = 25 chars (server-generated
                // public reference, ADR-0008).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'order_id' => [
                // The committed order snapshot this attempt pays (FK;
                // amounts were cross-checked against it at initiation).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'provider' => [
                // Adapter identity ('fake' default; DEC-006 provider TBD).
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'amount_minor' => [
                // Verified against the order snapshot at initiation time.
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'status' => [
                // Payment-side machine, separate from the order status:
                // initiated -> redirected|succeeded|failed|expired|cancelled.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'initiated',
            ],
            'redirect_url' => [
                // Provider-hosted payment page (NULL for redirect-less
                // methods; never null with the fake adapter).
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'return_url' => [
                // Buyer landing after the provider redirect (NOT proof of
                // payment — PRD §6.6).
                'type'       => 'VARCHAR',
                'constraint' => 500,
            ],
            'cancel_url' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'idempotency_key' => [
                // Checkout-generated key; replay returns the SAME attempt
                // (no double attempt, mirroring CHK-004 posture).
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
            'expires_at' => [
                // Payment-window expiry anchor (ATTEMPT_TTL, rules-driven).
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('attempt_ref');
        $this->forge->addUniqueKey('idempotency_key');
        $this->forge->addKey('order_id');
        $this->forge->addKey(['order_id', 'status']);
        $this->forge->addKey(['provider', 'status']);
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->createTable('payment_attempts');

        // ----------------------------------------------------------------
        // payment_transactions (PAY-003/PAY-004; PRD §10.7)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'attempt_id' => [
                // The attempt the provider confirmed.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'provider_txn_id' => [
                // Provider-side transaction reference (markPaid context).
                // UNIQUE is NOT physical: MySQL UNIQUE keys over nullable
                // columns still allow duplicates of NULL and the composite
                // (provider, provider_txn_id) uniqueness is enforced
                // domain-side in ProcessWebhook (find-then-insert inside
                // one DB transaction); a plain KEY supports the lookup.
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'provider_event_id' => [
                // First webhook event that verified this transaction
                // (traceability anchor back into payment_webhook_events).
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'amount_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'status' => [
                // pending -> verified|failed; verified/failed terminal.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'pending',
            ],
            'verified_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                // Insert-only child: no updated_at, no soft deletes.
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('attempt_id');
        $this->forge->addKey('provider_txn_id');
        $this->forge->addKey('order_id');
        $this->forge->addForeignKey('attempt_id', 'payment_attempts', 'id');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->createTable('payment_transactions');

        // ----------------------------------------------------------------
        // payment_webhook_events (PAY-003/PAY-004/PAY-005; PRD §10.7)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'provider' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'provider_event_id' => [
                // THE idempotency anchor (invariant 6 / PAY-004): the
                // provider's own event id, UNIQUE — a re-delivered event
                // resolves to the existing row instead of re-running the
                // business effect.
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'event_type' => [
                // Provider vocabulary (free-form; mapping lives in the
                // gateway adapters).
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'payload_redacted' => [
                // Sanitized copy ONLY: gateway adapters rebuild the payload
                // from a key whitelist (event/transaction/kind/order/
                // amount/currency) — no secrets, no card data, no raw
                // provider echo (PAY-005).
                'type' => 'TEXT',
            ],
            'signature_valid' => [
                // 1 = signature verified before processing; 0 = rejected
                // payload kept for forensics (PAY-003).
                'type'     => 'TINYINT',
                'constraint' => 1,
                'unsigned' => true,
            ],
            'received_at' => [
                'type' => 'DATETIME',
            ],
            'processed_at' => [
                // Idempotent-processing marker: set once the event's
                // disposition (business effect OR deliberate no-op) is
                // committed.
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('provider_event_id');
        $this->forge->addKey('provider');
        // NOTE: no separate plain addKey('provider_event_id') — SQLite (and
        // MySQL) derive the index name from the column, so a plain key and a
        // unique key over the SAME column collide ("index
        // payment_webhook_events_provider_event_id already exists"). The
        // unique key already covers lookups by that column.
        $this->forge->createTable('payment_webhook_events');

        // ----------------------------------------------------------------
        // refunds (PAY-007; PRD §10.7)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'refund_ref' => [
                // "RF-" + 22-char OpaqueId (server-generated public ref).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'payment_transaction_id' => [
                // The ORIGINAL verified transaction being refunded —
                // the refund is a separate movement, never a rewrite.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'amount_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'reason' => [
                // Human context; no secrets ever (PRD §14.1 L6).
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'status' => [
                // requested -> approved|processed|rejected;
                // approved -> processed|rejected (terminal: processed,
                // rejected).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'requested',
            ],
            'provider_refund_id' => [
                // Provider-side refund reference once known.
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'actor_id' => [
                // Admin/support user who initiated the refund; NULL when
                // provider-driven (webhook refund_processed).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
            'processed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('refund_ref');
        $this->forge->addKey('order_id');
        $this->forge->addKey('status');
        $this->forge->addForeignKey('payment_transaction_id', 'payment_transactions', 'id');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->addForeignKey('actor_id', 'users', 'id');
        $this->forge->createTable('refunds');
    }

    public function down(): void
    {
        // Reverse order: refunds -> webhook events -> transactions -> attempts.
        $this->forge->dropTable('refunds', true);
        $this->forge->dropTable('payment_webhook_events', true);
        $this->forge->dropTable('payment_transactions', true);
        $this->forge->dropTable('payment_attempts', true);
    }
}
