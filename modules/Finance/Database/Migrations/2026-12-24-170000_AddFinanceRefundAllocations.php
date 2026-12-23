<?php

declare(strict_types=1);

namespace Modules\Finance\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * P1-RF-01 cumulative refund allocation anchor (financial P1 follow-up;
 * ADR-0031; docs/plans/2026-12-24-financial-p1-refund-allocation.md).
 *
 * Two projection tables (NOT ledger facts — ledger rows stay append-only,
 * invariant 9):
 *
 *   finance_refund_allocations — the order-level cumulative allocation
 *     state AND the serialization anchor of every refund-adjustment
 *     event: UNIQUE (order_id) identity; the immutable captured total /
 *     discount snapshot (drift detection — a disagreement is HELD,
 *     never re-baselined); the cumulative buyer-refund /
 *     subsidy-reversal / creator-reversal totals the ledger has
 *     ACTUALLY applied; the monotonic allocation_version.
 *
 *   finance_refund_allocation_creators — the per-creator APPLIED
 *     cumulative state (UNIQUE (allocation_id, creator_id)); rewritten
 *     atomically with the order-level columns inside the booking
 *     transaction so the per-creator delta of the next event is always
 *     new-cumulative-allocation minus STORED-applied (never a
 *     recomputation of history).
 *
 * Why an anchor table (the alternative considered): re-deriving the
 * cumulative totals from ledger_entries would depend on account↔creator
 * resolution and per-creator SUMs inside the locking boundary, and would
 * leave no explicit, auditable "applied" state to diff against — the
 * instruction §2.4(8) explicitly permits the cumulative projection/
 *     anchor table with exactly this migration + unique-constraint +
 *     schema-contract coverage.
 *
 * Conventions (mirrors CreateFinanceTables): BIGINT unsigned PKs; FKs
 * RESTRICT; DATETIME timestamps; INT unsigned money; CHAR(3) currency;
 * utf8mb4 inherited; no table attributes (SQLite lane portability).
 * Reversible: down() drops both tables (children first).
 *
 * @covers FIN-002 P1-RF-01
 */
final class AddFinanceRefundAllocations extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // finance_refund_allocations (order-level cumulative anchor)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'captured_total_minor' => [
                // Immutable snapshot T at anchor creation (drift = HELD).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'discount_minor' => [
                // Immutable snapshot D at anchor creation.
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'cumulative_buyer_refund_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'cumulative_subsidy_reversal_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'cumulative_creator_reversal_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'allocation_version' => [
                // Monotonic counter of applied refund operations.
                'type'     => 'INT',
                'unsigned' => true,
                'default' => 0,
            ],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_id', 'uk_finance_refund_allocations_order_id');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->createTable('finance_refund_allocations');

        // ----------------------------------------------------------------
        // finance_refund_allocation_creators (per-creator applied state)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'allocation_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'creator_id' => [
                // INT(11) UNSIGNED aligned with users.id (Shield) — the FK
                // requires the exact type; ledger_accounts.creator_id is
                // the same shape (a BIGINT here fails on MySQL 8.4 while
                // SQLite stays blind to widths — the F-06 lesson class).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'applied_reversal_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['allocation_id', 'creator_id'], 'uk_finance_refund_allocation_creators');
        $this->forge->addForeignKey('allocation_id', 'finance_refund_allocations', 'id');
        $this->forge->addForeignKey('creator_id', 'users', 'id');
        $this->forge->createTable('finance_refund_allocation_creators');
    }

    public function down(): void
    {
        $this->forge->dropTable('finance_refund_allocation_creators', true);
        $this->forge->dropTable('finance_refund_allocations', true);
    }
}
