<?php

declare(strict_types=1);

namespace Modules\Checkout\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Wave-6 follow-up: add the deferred FK `checkout_sessions.order_id ->
 * orders.id` (REA-MAP §10). The 0600 migration could NOT declare it
 * because `orders` only lands at 0700 in the fixed migrate --all order —
 * this 1400 follow-up closes that gap (0700 < 1400, so orders always
 * exists when this runs in the full sequence).
 *
 * Raw DDL: Forge's addForeignKey() is table-CREATE API and CI4 4.x has no
 * first-class "add FK to an existing table" helper, so this issues a
 * guarded raw ALTER (MySQL 8.x). Guards:
 *   - `order_id` column exists on checkout_sessions (0600);
 *   - `orders` table exists (0700 < 1400);
 *   - platform is MySQLi. NEEDS_REVIEW: the SQLite test lane skips FK DDL
 *     entirely — CI4 leaves SQLite foreign-key enforcement off by default,
 *     so the lane stays green and behaviorally identical (safe).
 * MySQL FKs allow NULL `order_id` (pre-confirmation sessions) — no data
 * guard is needed.
 *
 * Assumes the default empty table prefix (project migrations use plain
 * unprefixed names throughout).
 *
 * Idempotency: named constraint `fk_checkout_sessions_order`; a re-run
 * against an already-constrained table fails loudly at the runner (the
 * owner resolves by restoring schema order — down() drops it first).
 */
final class AddCheckoutOrderFk extends Migration
{
    private const CONSTRAINT = 'fk_checkout_sessions_order';

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $this->db->query(sprintf(
            'ALTER TABLE checkout_sessions ADD CONSTRAINT %s FOREIGN KEY (order_id) REFERENCES orders (id)',
            self::CONSTRAINT,
        ));
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $this->db->query(sprintf(
            'ALTER TABLE checkout_sessions DROP FOREIGN KEY %s',
            self::CONSTRAINT,
        ));
    }

    /**
     * MySQL-only, column/table-existence guarded (see class docblock).
     */
    private function shouldRun(): bool
    {
        if ($this->db->getPlatform() !== 'MySQLi') {
            // SQLite test lane / non-MySQL lanes skip raw FK DDL (NEEDS_REVIEW note above).
            return false;
        }

        return $this->db->tableExists('checkout_sessions')
            && $this->db->tableExists('orders')
            && $this->db->fieldExists('order_id', 'checkout_sessions');
    }
}
