<?php

declare(strict_types=1);

namespace Modules\Finance\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Finance module schema (FIN-001..006; PRD §10.4 table list; REA-MAP §4.9).
 *
 * One migration, eight tables (PLAN §3 migration order step: 2026-12-18-1100,
 * after users 0001 / catalog 0200 / license 0220 / order 0700 which the
 * FKs reference):
 *   commission_rules            — commission config at transaction time (FIN-001);
 *                                 ships EMPTY (DEC-010: no invented commission values).
 *   ledger_accounts            — owner-scoped account per (owner, creator, currency).
 *   ledger_transactions         — one append row per business fact + rule snapshot.
 *   ledger_entries              — append-only double-entry lines (invariant 9:
 *                                 NO updated_at, NO deletes, corrections = reversals).
 *   creator_statements          — per (creator, period, currency) statement rows.
 *   payout_requests             — request/approve/process workflow (invariant 10/13).
 *   payout_transactions         — provider transfer attempt rows.
 *   payout_reconciliation_items — provider-vs-book reconciliation (FIN-006).
 *
 * Conventions (mirrors Catalog/Order migrations): BIGINT unsigned PKs; FKs
 * with server-default RESTRICT (no explicit ON DELETE clause = RESTRICT, the
 * same shape the Catalog/Order migrations use; SQLite test lane stays green);
 * DATETIME timestamps; money INT unsigned minor units + CHAR(3) currency
 * (ADR-0010); statuses as plain VARCHAR validated by TransitionGuard
 * (schema stays CHECK-free); utf8mb4 inherited from the connection charset
 * (no table attributes passed so the SQLite lane stays portable).
 *
 * ledger_accounts deviation from the task sheet: the UNIQUE is
 * (owner_type, creator_id, currency) — NOT (owner_type, creator_id) — because
 * accounts are per-currency (findOrCreateCreatorAccount(creatorId, currency));
 * a two-column UNIQUE would forbid multi-currency creators. The platform
 * singleton (creator_id NULL) cannot rely on the index anyway (MySQL UNIQUE
 * ignores NULL duplicates), so it is enforced domain-side in the repository.
 *
 * @covers FIN-001 FIN-002 FIN-003 FIN-004 FIN-005 FIN-006
 */
final class CreateFinanceTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // commission_rules (FIN-001; DEC-010: ships EMPTY)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'rate_basis_points' => [
                // 0..10000 (0%..100%); DEC-010 default is 0 bps = TBD.
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'currency' => [
                // NULL = applies to any currency (resolution prefers
                // currency-specific rows over NULL-currency rows).
                'type'       => 'CHAR',
                'constraint' => 3,
                'null'       => true,
            ],
            'is_active' => [
                'type'      => 'TINYINT',
                'constraint' => 1,
                'unsigned'  => true,
                'default'   => 1,
            ],
            'version' => [
                // Config version snapshotted into ledger_transactions.
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 1,
            ],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('commission_rules');

        // ----------------------------------------------------------------
        // ledger_accounts (owner_type 'creator'|'platform', per currency)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'owner_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'creator_id' => [
                // NULL for the platform singleton row (one per currency,
                // enforced domain-side: MySQL UNIQUE ignores NULL duplicates).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // Per-currency scope (see class docblock for the deviation note).
        $this->forge->addUniqueKey(['owner_type', 'creator_id', 'currency']);
        $this->forge->addForeignKey('creator_id', 'users', 'id');
        $this->forge->createTable('ledger_accounts');

        // ----------------------------------------------------------------
        // ledger_transactions (one append row per business fact)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'txn_ref' => [
                // 'LT-' + OpaqueId (22 base62 chars) = 25 <= 32.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'refund_ref' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'payout_ref' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'kind' => [
                // order_settlement|refund_adjustment|payout|reversal|adjustment
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'commission_config_snapshot' => [
                // JSON {rule_id, rate_bps, version} or {default:true, rate_bps:0}
                // — FIN-001: rate + config version snapshotted at transaction
                // time so later rule edits never rewrite history.
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('txn_ref');
        $this->forge->addKey('order_id');
        $this->forge->addKey('kind');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->createTable('ledger_transactions');

        // ----------------------------------------------------------------
        // ledger_entries (append-only lines — invariant 9: no updates,
        // no deletes, no updated_at; corrections are reversal entries)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'ledger_transaction_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'ledger_account_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'direction' => [
                // 'debit'|'credit'.
                'type'       => 'VARCHAR',
                'constraint' => 4,
            ],
            'category' => [
                // gross_sales|platform_fee|creator_payable|refund|adjustment|payout
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'amount_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('ledger_account_id');
        $this->forge->addKey('ledger_transaction_id');
        $this->forge->addForeignKey('ledger_transaction_id', 'ledger_transactions', 'id');
        $this->forge->addForeignKey('ledger_account_id', 'ledger_accounts', 'id');
        $this->forge->createTable('ledger_entries');

        // ----------------------------------------------------------------
        // creator_statements (FIN-003)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'creator_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'period_start' => ['type' => 'DATETIME'],
            'period_end'   => ['type' => 'DATETIME'],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'gross_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'fee_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'refund_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'adjustment_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'payable_minor' => [
                // Computed at generation: gross - fee - refund - adjustment.
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'generated_at' => ['type' => 'DATETIME'],
            'created_at'   => ['type' => 'DATETIME'],
            'updated_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // Idempotency: one statement per (creator, period, currency).
        $this->forge->addUniqueKey(['creator_id', 'period_start', 'period_end', 'currency']);
        $this->forge->addKey('creator_id');
        $this->forge->addForeignKey('creator_id', 'users', 'id');
        $this->forge->createTable('creator_statements');

        // ----------------------------------------------------------------
        // payout_requests (FIN-004/005; invariant 10/13)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'payout_ref' => [
                // 'PO-' + OpaqueId = 25 <= 32.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'creator_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'amount_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'status' => [
                // requested→approved|rejected; approved→processed|failed
                // (terminal: processed/rejected/failed) via TransitionGuard.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'requested',
            ],
            'requested_by' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'approved_by' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'reason' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'provider_ref' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'created_at'   => ['type' => 'DATETIME'],
            'updated_at'   => ['type' => 'DATETIME'],
            'processed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('payout_ref');
        $this->forge->addKey('creator_id');
        $this->forge->addKey('status');
        $this->forge->addForeignKey('creator_id', 'users', 'id');
        $this->forge->addForeignKey('requested_by', 'users', 'id');
        $this->forge->addForeignKey('approved_by', 'users', 'id');
        $this->forge->createTable('payout_requests');

        // ----------------------------------------------------------------
        // payout_transactions (FIN-005/006)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'payout_request_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'provider_ref' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'amount_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'status' => [
                // sent→confirmed|failed (PayoutTransactionStatus MAP).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'sent',
            ],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('payout_request_id');
        $this->forge->addForeignKey('payout_request_id', 'payout_requests', 'id');
        $this->forge->createTable('payout_transactions');

        // ----------------------------------------------------------------
        // payout_reconciliation_items (FIN-006)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'payout_transaction_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'expected_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'observed_minor' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'null'       => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'source' => [
                // 'provider'|'bank'
                'type'       => 'VARCHAR',
                'constraint' => 50,
            ],
            'observed_ref' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'status' => [
                // pending→matched|mismatched (ReconciliationItemStatus MAP).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'pending',
            ],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('status');
        $this->forge->addForeignKey('payout_transaction_id', 'payout_transactions', 'id');
        $this->forge->createTable('payout_reconciliation_items');
    }

    public function down(): void
    {
        // Reverse dependency order (children first).
        $this->forge->dropTable('payout_reconciliation_items', true);
        $this->forge->dropTable('payout_transactions', true);
        $this->forge->dropTable('payout_requests', true);
        $this->forge->dropTable('creator_statements', true);
        $this->forge->dropTable('ledger_entries', true);
        $this->forge->dropTable('ledger_transactions', true);
        $this->forge->dropTable('ledger_accounts', true);
        $this->forge->dropTable('commission_rules', true);
    }
}
