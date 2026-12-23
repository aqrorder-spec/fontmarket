<?php

declare(strict_types=1);

namespace Modules\Finance\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Finance\Domain\Entities\LedgerAccount;
use Modules\Finance\Domain\Entities\LedgerTransaction;

/**
 * Finance idempotency anchors (ADR-0028, audit FIN-SCHEMA-001/002/003 @
 * a9d1743c): the database finally enforces the identities the finance
 * domain always assumed at the application layer —
 *
 *   ledger_accounts.account_key  NOT NULL + UNIQUE
 *     ('platform:{currency}' / 'creator:{id}:{currency}'): the platform
 *     singleton per currency becomes physically guaranteed — the old
 *     (owner_type, creator_id, currency) UNIQUE cannot back it because
 *     MySQL/MariaDB UNIQUE indexes ignore NULL creator_id rows (duplicate
 *     platform accounts per currency were insertable under the
 *     read-then-insert window of findOrCreatePlatformAccount);
 *
 *   ledger_transactions.source_key  NULL + UNIQUE
 *     ('{kind}:{order_id|refund_ref|payout_ref}'; NULL for manual
 *     'adjustment' rows): one append row per business fact — settlement,
 *     refund adjustment and payout re-append collide physically instead
 *     of relying on the application-level findByOrderAndKind /
 *     findByRefAndKind guards alone;
 *
 *   payout_transactions UNIQUE (payout_request_id)
 *     (uk_payout_transactions_payout_request_id): at most one provider
 *     transfer row per payout request (FIN-001 worker race backstop).
 *
 * Data preflight (fail loud by design — a pre-existing duplicate platform
 * account / duplicate business-fact ledger row / double payout transfer
 * is a reconciliation incident to resolve BEFORE the invariant is
 * enforced, not data to paper over; same posture as the session-19
 * settlement invariants note).
 *
 * Backfill runs in PHP through the DOMAIN derivations (single source of
 * truth shared with the repository writers) so both engines (MySQL 8.4,
 * SQLite test lane) get identical key formats without SQL-dialect
 * string concatenation.
 *
 * Reversible: down() drops the three unique keys and the two added
 * columns, and restores the plain payout lookup key.
 *
 * @covers FIN-001 FIN-002 FIN-004 FIN-005 (ADR-0028)
 */
final class AddFinanceIdempotencyAnchors extends Migration
{
    /** Explicit index names (identical on both drivers). */
    private const UK_ACCOUNT_KEY = 'uk_ledger_accounts_account_key';

    private const UK_SOURCE_KEY = 'uk_ledger_transactions_source_key';

    private const UK_PAYOUT_REQUEST = 'uk_payout_transactions_payout_request_id';

    public function up(): void
    {
        // ----------------------------------------------------------------
        // (1) ledger_accounts.account_key
        // ----------------------------------------------------------------
        $this->forge->addColumn('ledger_accounts', [
            'account_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => false,
                'default'    => '', // portable NOT NULL backfill carrier
            ],
        ]);

        foreach ($this->db->table('ledger_accounts')->get()->getResultArray() as $row) {
            $this->db->table('ledger_accounts')
                ->where('id', (int) $row['id'])
                ->update(['account_key' => LedgerAccount::deriveAccountKey(
                    (string) $row['owner_type'],
                    $row['creator_id'] === null ? null : (int) $row['creator_id'],
                    (string) $row['currency'],
                )]);
        }

        $this->preflightDuplicates(
            'ledger_accounts',
            'account_key',
            'duplicate ledger account identity (the platform singleton per currency was violated)',
        );

        $this->forge->addUniqueKey('account_key', self::UK_ACCOUNT_KEY);
        $this->forge->processIndexes('ledger_accounts');

        // ----------------------------------------------------------------
        // (2) ledger_transactions.source_key
        // ----------------------------------------------------------------
        $this->forge->addColumn('ledger_transactions', [
            'source_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 96,
                'null'       => true,
            ],
        ]);

        foreach ($this->db->table('ledger_transactions')->get()->getResultArray() as $row) {
            $this->db->table('ledger_transactions')
                ->where('id', (int) $row['id'])
                ->update(['source_key' => LedgerTransaction::deriveSourceKey(
                    (string) $row['kind'],
                    $row['order_id'] === null ? null : (int) $row['order_id'],
                    $row['refund_ref'] === null ? null : (string) $row['refund_ref'],
                    $row['payout_ref'] === null ? null : (string) $row['payout_ref'],
                )]);
        }

        $this->preflightDuplicates(
            'ledger_transactions',
            'source_key',
            'duplicate business-fact ledger transactions (double settlement/refund-adjustment/payout predates the anchor)',
        );

        $this->forge->addUniqueKey('source_key', self::UK_SOURCE_KEY);
        $this->forge->processIndexes('ledger_transactions');

        // ----------------------------------------------------------------
        // (3) payout_transactions UNIQUE (payout_request_id)
        //
        // Index mechanics: the UNIQUE key is CREATED FIRST under an
        // explicit name (MySQL refuses to drop the plain payout_request_id
        // lookup key while the FOREIGN KEY constraint on the same column
        // has no other covering index — errno 1553), and only then is the
        // legacy plain key dropped — the session-19 settlement-invariants
        // discipline.
        // ----------------------------------------------------------------
        $this->preflightDuplicates(
            'payout_transactions',
            'payout_request_id',
            'duplicate payout transfer rows (two workers already recorded the same payout request)',
        );

        $this->forge->addUniqueKey('payout_request_id', self::UK_PAYOUT_REQUEST);
        $this->forge->processIndexes('payout_transactions');

        $this->dropLegacyPlainKey('payout_transactions', 'payout_request_id');
    }

    public function down(): void
    {
        $this->dropNamedKey('payout_transactions', self::UK_PAYOUT_REQUEST);
        $this->forge->addKey('payout_request_id');
        $this->forge->processIndexes('payout_transactions');

        $this->dropNamedKey('ledger_transactions', self::UK_SOURCE_KEY);
        $this->forge->dropColumn('ledger_transactions', 'source_key');

        $this->dropNamedKey('ledger_accounts', self::UK_ACCOUNT_KEY);
        $this->forge->dropColumn('ledger_accounts', 'account_key');
    }

    /**
     * Fail-loud data preflight: any duplicate of the incoming anchor
     * column is a reconciliation incident, not data to silently paper
     * over while creating the UNIQUE index.
     */
    private function preflightDuplicates(string $table, string $column, string $incidentDescription): void
    {
        $duplicates = $this->db->table($table)
            ->select($column)
            ->where($column . ' IS NOT NULL', null, false)
            ->groupBy($column)
            ->having('COUNT(*) >', 1)
            ->get()
            ->getResultArray();

        if ($duplicates !== []) {
            $keys = implode(', ', array_column($duplicates, $column));

            throw new \RuntimeException(sprintf(
                'Migration %s preflight: %s in table %s (duplicate value(s): %s) — resolve the incident before enforcing the invariant.',
                'AddFinanceIdempotencyAnchors',
                $incidentDescription,
                $table,
                $keys,
            ));
        }
    }

    /**
     * Driver-aware drop of a legacy auto-named plain key: MySQLi named it
     * by the bare column; SQLite3's Forge named it <table>_<column>.
     */
    private function dropLegacyPlainKey(string $table, string $column): void
    {
        $prefixed = $this->db->DBPrefix . $table;

        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($prefixed)
                . ' DROP INDEX ' . $this->db->escapeIdentifiers($column),
            );

            return;
        }

        $this->db->query(
            'DROP INDEX IF EXISTS ' . $this->db->escapeIdentifiers($prefixed . '_' . $column),
        );
    }

    /**
     * Driver-aware drop of an explicitly-named index (identical name on
     * both drivers); SQLite needs IF EXISTS for idempotent rollback.
     */
    private function dropNamedKey(string $table, string $indexName): void
    {
        $prefixed = $this->db->DBPrefix . $table;

        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($prefixed)
                . ' DROP INDEX ' . $this->db->escapeIdentifiers($indexName),
            );

            return;
        }

        $this->db->query(
            'DROP INDEX IF EXISTS ' . $this->db->escapeIdentifiers($indexName),
        );
    }
}
