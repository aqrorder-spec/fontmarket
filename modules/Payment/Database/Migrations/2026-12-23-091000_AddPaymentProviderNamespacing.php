<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Payment provider namespacing (ADR-0028, audit DB-PAY-001 @ a9d1743c):
 * provider identity columns stop being globally-namespaced —
 *
 *   payment_webhook_events: UNIQUE (provider, provider_event_id)
 *     (uk_payment_webhook_events_provider_event) replaces the legacy
 *     single-column UNIQUE on provider_event_id: the webhook intake's
 *     idempotency anchor (invariant 6 / PAY-004) is per PROVIDER — two
 *     providers may legitimately reuse an event id, one provider may
 *     not replay it. The repository lookup
 *     findByProviderEventId(provider, eventId) was already composite —
 *     the schema now agrees.
 *
 *   payment_transactions: gains `provider` VARCHAR(50) NOT NULL
 *     (backfilled from payment_attempts.provider — the attempt row is
 *     the canonical provider source of every transaction) and UNIQUE
 *     (provider, provider_txn_id) (uk_payment_transactions_provider_txn)
 *     replaces the legacy single-column unique
 *     uk_payment_transactions_provider_txn_id: one provider transaction
 *     settles at most one attempt per provider. The old GLOBAL unique
 *     over-constrained across providers (two providers' "ftxn-123" are
 *     different real-world movements) while the domain lookup was
 *     already provider-scoped (SettlePaymentSucceeded /
 *     DatabasePaymentTransactionRepository::findByProviderTxnId).
 *
 * Data preflight (fail loud by design): after the provider backfill, a
 * duplicate (provider, provider_txn_id) pair is a double-settlement
 * that predates the composite invariant — a reconciliation incident to
 * resolve first (same posture as the session-19 note).
 *
 * Index mechanics (session-19 discipline): composite UNIQUE keys are
 * CREATED FIRST under explicit names, legacy keys drop afterwards;
 * the legacy single-column unique names are either explicit
 * (payment_transactions) or driver-auto-named
 * (payment_webhook_events: MySQLi bare column, SQLite3
 * <table>_<column>) — the drops are driver-aware. The plain `provider`
 * lookup key on payment_webhook_events is redundant under the
 * composite's leftmost prefix and is dropped.
 *
 * Reversible: down() restores the legacy single-column uniques, the
 * plain provider key, and drops the provider column.
 *
 * @covers PAY-003 PAY-004 PAY-006 (ADR-0028)
 */
final class AddPaymentProviderNamespacing extends Migration
{
    /** Explicit index names (identical on both drivers). */
    private const UK_WEBHOOK_PROVIDER_EVENT = 'uk_payment_webhook_events_provider_event';

    private const UK_TXN_PROVIDER_TXN = 'uk_payment_transactions_provider_txn';

    public function up(): void
    {
        // ----------------------------------------------------------------
        // (1) payment_transactions.provider (backfilled from the attempt)
        // ----------------------------------------------------------------
        $this->forge->addColumn('payment_transactions', [
            'provider' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => false,
                'default'    => '', // portable NOT NULL backfill carrier
            ],
        ]);

        // The attempt row is the canonical provider source (FK guarantees
        // the join matches; a subquery UPDATE runs identically on MySQL
        // and SQLite).
        $this->db->query(
            'UPDATE ' . $this->db->DBPrefix . 'payment_transactions'
            . ' SET provider = (SELECT pa.provider FROM ' . $this->db->DBPrefix . 'payment_attempts pa'
            . ' WHERE pa.id = ' . $this->db->DBPrefix . 'payment_transactions.attempt_id)',
        );

        $orphanProviderRows = $this->db->table('payment_transactions')
            ->select('id')
            ->where('provider', '')
            ->countAllResults();

        if ($orphanProviderRows > 0) {
            throw new \RuntimeException(sprintf(
                'Migration AddPaymentProviderNamespacing preflight: %d payment_transactions row(s) could not be '
                . 'backfilled with a provider from their attempt — resolve the data incident before namespacing.',
                $orphanProviderRows,
            ));
        }

        $this->preflightCompositeDuplicates(
            'payment_transactions',
            ['provider', 'provider_txn_id'],
            'duplicate provider transaction identities (a double-settlement predates the composite invariant)',
        );

        $this->forge->addUniqueKey(['provider', 'provider_txn_id'], self::UK_TXN_PROVIDER_TXN);
        $this->forge->processIndexes('payment_transactions');

        $this->dropNamedKey('payment_transactions', 'uk_payment_transactions_provider_txn_id');

        // ----------------------------------------------------------------
        // (2) payment_webhook_events composite idempotency anchor
        // ----------------------------------------------------------------
        $this->preflightCompositeDuplicates(
            'payment_webhook_events',
            ['provider', 'provider_event_id'],
            'duplicate provider event identities',
        );

        $this->forge->addUniqueKey(['provider', 'provider_event_id'], self::UK_WEBHOOK_PROVIDER_EVENT);
        $this->forge->processIndexes('payment_webhook_events');

        $this->dropLegacyAutoNamedUnique('payment_webhook_events', 'provider_event_id');
        $this->dropLegacyAutoNamedKey('payment_webhook_events', 'provider');
    }

    public function down(): void
    {
        // Restore the legacy single-column webhook anchor first.
        $this->forge->addUniqueKey('provider_event_id');
        $this->forge->addKey('provider');
        $this->forge->processIndexes('payment_webhook_events');
        $this->dropNamedKey('payment_webhook_events', self::UK_WEBHOOK_PROVIDER_EVENT);

        // Restore the legacy single-column transaction anchor, then drop
        // the composite and the provider column.
        $this->forge->addUniqueKey('provider_txn_id', 'uk_payment_transactions_provider_txn_id');
        $this->forge->processIndexes('payment_transactions');
        $this->dropNamedKey('payment_transactions', self::UK_TXN_PROVIDER_TXN);
        $this->forge->dropColumn('payment_transactions', 'provider');
    }

    /**
     * Fail-loud preflight: any duplicate of the incoming composite
     * anchor is a reconciliation incident, not data to paper over.
     *
     * @param list<string> $columns
     */
    private function preflightCompositeDuplicates(string $table, array $columns, string $incidentDescription): void
    {
        $builder = $this->db->table($table)
            ->select(implode(', ', $columns) . ', COUNT(*) AS occurrences')
            ->where($columns[1] . ' IS NOT NULL', null, false)
            ->groupBy(implode(', ', $columns))
            ->having('COUNT(*) >', 1);

        $duplicates = $builder->get()->getResultArray();

        if ($duplicates !== []) {
            throw new \RuntimeException(sprintf(
                'Migration AddPaymentProviderNamespacing preflight: %s in table %s (%d duplicate group(s)) — '
                . 'resolve the incident before enforcing the invariant.',
                $incidentDescription,
                $table,
                count($duplicates),
            ));
        }
    }

    /**
     * Driver-aware drop of a legacy AUTO-NAMED UNIQUE key: MySQLi named it
     * by the bare column; SQLite3's Forge named it <table>_<column>.
     */
    private function dropLegacyAutoNamedUnique(string $table, string $column): void
    {
        $this->dropAutoNamedIndex($table, $column);
    }

    /**
     * Driver-aware drop of a legacy auto-named plain key (same naming
     * rules as the unique variant).
     */
    private function dropLegacyAutoNamedKey(string $table, string $column): void
    {
        $this->dropAutoNamedIndex($table, $column);
    }

    private function dropAutoNamedIndex(string $table, string $column): void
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
