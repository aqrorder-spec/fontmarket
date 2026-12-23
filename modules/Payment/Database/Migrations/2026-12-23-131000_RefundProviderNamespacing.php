<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Refund provider namespacing + cumulative-refund anchor (ADR-0028 wave-2
 * pattern extended by wave 3; audit PAY-002 @ a9d1743c):
 *
 *   refunds: gains `provider` VARCHAR(50) NOT NULL (backfilled from the
 *     parent payment transaction — a refund moves money through the
 *     SAME provider the original transaction settled through) and a
 *     composite UNIQUE (provider, provider_refund_id)
 *     (uk_refunds_provider_refund): one provider refund reference is
 *     refundable at most once per provider — the physical backstop of
 *     the duplicate-refund-webhook race (PAY-006) and the provider-side
 *     idempotency of manual refunds (PAY-002). A NULL provider_refund_id
 *     (not yet known / manual reconciliation) stays exempt from the
 *     composite on both drivers.
 *
 * Data preflight (fail loud by design): a refund row that cannot be
 * backfilled with its transaction's provider is a data incident to
 * resolve first; a duplicate (provider, provider_refund_id) group after
 * the backfill is a double-refund that predates the invariant — same
 * posture as every wave-2 anchor migration.
 *
 * The application-side cumulative bound (SUM of non-rejected refunds
 * against the paid total) lives in the command layer — the schema
 * anchor backs it under races.
 *
 * Reversible: down() drops the composite and the provider column.
 *
 * @covers PAY-002 PAY-006
 */
final class RefundProviderNamespacing extends Migration
{
    /** Explicit composite index name (identical on both drivers). */
    private const UK_REFUND_PROVIDER_REFUND = 'uk_refunds_provider_refund';

    public function up(): void
    {
        // (1) provider column + backfill from the parent transaction.
        $this->forge->addColumn('refunds', [
            'provider' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => false,
                'default'    => '', // portable NOT NULL backfill carrier
            ],
        ]);

        // The parent transaction is the canonical provider source (the FK
        // payment_transaction_id guarantees the join matches; a subquery
        // UPDATE runs identically on MySQL and SQLite).
        $this->db->query(
            'UPDATE ' . $this->db->DBPrefix . 'refunds'
            . ' SET provider = (SELECT pt.provider FROM ' . $this->db->DBPrefix . 'payment_transactions pt'
            . ' WHERE pt.id = ' . $this->db->DBPrefix . 'refunds.payment_transaction_id)',
        );

        $orphanProviderRows = $this->db->table('refunds')
            ->select('id')
            ->where('provider', '')
            ->countAllResults();

        if ($orphanProviderRows > 0) {
            throw new \RuntimeException(sprintf(
                'Migration RefundProviderNamespacing preflight: %d refunds row(s) could not be '
                . 'backfilled with a provider from their payment transaction — resolve the data incident first.',
                $orphanProviderRows,
            ));
        }

        // (2) Composite anchor preflight: duplicates are incidents.
        $duplicates = $this->db->table('refunds')
            ->select('provider, provider_refund_id, COUNT(*) AS occurrences')
            ->where('provider_refund_id IS NOT NULL', null, false)
            ->groupBy('provider, provider_refund_id')
            ->having('COUNT(*) >', 1)
            ->get()
            ->getResultArray();

        if ($duplicates !== []) {
            throw new \RuntimeException(sprintf(
                'Migration RefundProviderNamespacing preflight: duplicate (provider, provider_refund_id) '
                . 'groups in refunds (%d group(s)) — a double-refund predates the invariant; resolve it first.',
                count($duplicates),
            ));
        }

        // (3) Create the composite, then drop nothing (no legacy unique
        // existed on provider_refund_id — the plain column had no key).
        $this->forge->addUniqueKey(['provider', 'provider_refund_id'], self::UK_REFUND_PROVIDER_REFUND);
        $this->forge->processIndexes('refunds');
    }

    public function down(): void
    {
        // Drop the composite anchor (driver-aware: SQLite needs IF EXISTS
        // for idempotent rollback), then the provider column.
        $prefixed = $this->db->DBPrefix . 'refunds';

        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($prefixed)
                . ' DROP INDEX ' . $this->db->escapeIdentifiers(self::UK_REFUND_PROVIDER_REFUND),
            );
        } else {
            $this->db->query(
                'DROP INDEX IF EXISTS ' . $this->db->escapeIdentifiers(self::UK_REFUND_PROVIDER_REFUND),
            );
        }

        $this->forge->dropColumn('refunds', 'provider');
    }
}
