<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Settlement invariants (session-19, F-10): the database finally enforces
 * the identities the payment domain always assumed —
 *
 *   payment_transactions.attempt_id UNIQUE
 *     (uk_payment_transactions_attempt_id): at most ONE transaction row
 *     per payment attempt (the repository contract's singular
 *     findForAttempt, now schema-backed); with every settlement writer
 *     (webhook payment_succeeded + reconciliation) going through the
 *     shared SettlePaymentSucceeded protocol — attempt row lock +
 *     canonical re-read + this unique — "one attempt → at most one
 *     verified settlement" is guaranteed under concurrency, not just
 *     application-level find-then-insert;
 *
 *   payment_transactions.provider_txn_id UNIQUE
 *     (uk_payment_transactions_provider_txn_id; nullable column):
 *     one provider transaction identity settles at most one attempt;
 *     MySQL InnoDB and SQLite both treat NULLs as distinct in unique
 *     indexes, so pending/null rows are unaffected — verified/failed
 *     rows always carry the provider reference and are constrained;
 *
 *   payment_webhook_events.provider_event_id — already UNIQUE from the
 *     base 2026-12-18-080000 migration (the PAY-004 idempotency anchor);
 *     unchanged here.
 *
 * NOT added (deliberate): a UNIQUE on payment_transactions.order_id — one
 * order legitimately carries a failed attempt's transaction row plus the
 * retry attempt's verified row; "one order → one paid transition" stays
 * owned by the order status machine + TransitionGuard, which the shared
 * settlement protocol now serializes with.
 *
 * Index mechanics (two driver quirks handled explicitly):
 *   1. CI4's two forges NAME auto-named keys differently (MySQLi: bare
 *      column; SQLite3: <prefixed-table>_<columns>) and Forge::dropKey()
 *      prefixes blindly — the drop statements are issued driver-aware;
 *   2. MySQL refuses to drop the plain attempt_id lookup key while the
 *      attempt_id FOREIGN KEY constraint has no other covering index
 *      (errno 1553) — so the UNIQUE keys are CREATED FIRST under
 *      explicit names (covering the columns), and only then are the
 *      plain keys dropped.
 *
 * Data note for owner databases: applying this migration to a database
 * that already contains duplicate non-null provider_txn_id rows (a
 * double-settlement that predates the serialization protocol) FAILS the
 * index creation — by design; such rows are a reconciliation incident
 * to resolve before the invariant is enforced, not data to paper over.
 *
 * Reversible: down() drops both unique keys and restores the plain
 * lookup keys.
 *
 * @covers PAY-003 PAY-004 PAY-006
 */
final class AddSettlementInvariantsToPaymentTables extends Migration
{
    /** Index names (explicit, identical on both drivers). */
    private const UK_ATTEMPT = 'uk_payment_transactions_attempt_id';

    private const UK_PROVIDER_TXN = 'uk_payment_transactions_provider_txn_id';

    public function up(): void
    {
        // (1) Create the UNIQUE keys FIRST (MySQL FK safety: the
        // attempt_id foreign key must keep a covering index at all times).
        $this->forge->addUniqueKey('attempt_id', self::UK_ATTEMPT);
        $this->forge->addUniqueKey('provider_txn_id', self::UK_PROVIDER_TXN);
        $this->forge->processIndexes('payment_transactions');

        // (2) Drop the now-redundant plain lookup keys (the uniques cover
        // the same columns).
        $this->dropLegacyPlainKey('attempt_id');
        $this->dropLegacyPlainKey('provider_txn_id');
    }

    public function down(): void
    {
        $this->dropNamedKey(self::UK_PROVIDER_TXN);
        $this->dropNamedKey(self::UK_ATTEMPT);

        $this->forge->addKey('attempt_id');
        $this->forge->addKey('provider_txn_id');
        $this->forge->processIndexes('payment_transactions');
    }

    /**
     * Driver-aware drop of a legacy auto-named plain key: MySQLi named it
     * by the bare column; SQLite3's Forge named it
     * <prefixed-table>_<column>.
     */
    private function dropLegacyPlainKey(string $column): void
    {
        $table = $this->db->DBPrefix . 'payment_transactions';

        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($table)
                . ' DROP INDEX ' . $this->db->escapeIdentifiers($column),
            );

            return;
        }

        $this->db->query(
            'DROP INDEX ' . $this->db->escapeIdentifiers($table . '_' . $column),
        );
    }

    /**
     * Driver-aware drop of an explicitly-named index (identical name on
     * both drivers).
     */
    private function dropNamedKey(string $indexName): void
    {
        $table = $this->db->DBPrefix . 'payment_transactions';

        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($table)
                . ' DROP INDEX ' . $this->db->escapeIdentifiers($indexName),
            );

            return;
        }

        $this->db->query(
            'DROP INDEX ' . $this->db->escapeIdentifiers($indexName),
        );
    }
}
