<?php

declare(strict_types=1);

namespace Modules\Finance\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Widen ledger_entries.direction VARCHAR(4) -> VARCHAR(6) (F-06, financial
 * P0 wave CI-feedback remediation; final run 51428563098 feedback).
 *
 * REA of the CI MySQL 8.4 lane: the domain direction vocabulary is
 * 'debit' (5 chars) / 'credit' (6 chars) — the LedgerEntry::DIRECTION_*
 * constants and every production ledger write use them — but the column
 * was declared VARCHAR(4). MySQL strict mode rejects the write ("Data
 * too long for column 'direction'"); SQLite ignores declared widths, so
 * every local (SQLite) lane stayed green and the latent schema bug
 * surfaced only when the F-05 payout-concurrency seeding wrote a REAL
 * 'credit' entry in CI. This is a PRODUCTION schema bug, not a test bug:
 * on a real MySQL deployment every RecordOrderSettlement /
 * RecordRefundAdjustment / ProcessPayout ledger write would fail.
 *
 * The widening is metadata-only (no row can hold more than 4 valid
 * characters today on MySQL — none ever landed — and SQLite rows already
 * hold the full words): instant, no data rewrite.
 *
 * `null => false` is EXPLICIT: the CI4 SQLite Forge modifyColumn rebuild
 * makes an unspecified null a NULLABLE column ("Unlike when creating a
 * table, if null is not specified, the column will be NULL"), which would
 * silently relax the NOT NULL invariant this wave exists to enforce.
 *
 * Reversible: down() narrows back to VARCHAR(4) — legal only while rows
 * hold <= 4 characters (empty/dev databases); MySQL strict mode will
 * refuse the narrowing once 'debit'/'credit' rows exist, which is the
 * desired fail-loud posture.
 *
 * @covers FIN-002 (ledger entries append-only lines; ADR-0010 direction vocabulary)
 */
final class WidenLedgerEntryDirection extends Migration
{
    public function up(): void
    {
        $this->forge->modifyColumn('ledger_entries', [
            'direction' => [
                // Same name => MODIFY on MySQL (no CHANGE/rename); the
                // SQLite lane rebuilds the table through the same field
                // definition.
                'name'       => 'direction',
                'type'       => 'VARCHAR',
                'constraint' => 6,
                'null'       => false,
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->modifyColumn('ledger_entries', [
            'direction' => [
                'name'       => 'direction',
                'type'       => 'VARCHAR',
                'constraint' => 4,
                'null'       => false,
            ],
        ]);
    }
}
