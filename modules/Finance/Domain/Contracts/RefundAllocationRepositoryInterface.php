<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Modules\Finance\Domain\Entities\RefundAllocation;

/**
 * Cumulative refund allocation persistence (P1-RF-01; ADR-0031).
 *
 * `lockForOrder()` is the SERIALIZATION ANCHOR of the refund-adjustment
 * boundary — the same discipline the F-06 payout anchor established:
 *
 *   the identity locking read (UNIQUE order_id equality + FOR UPDATE on
 *   MySQLi, the allocation row AND its per-creator rows together) is
 *   designed to run INSIDE the caller's open AtomicTransaction, and the
 *   per-creator applied rows MUST be loaded as part of that locking read —
 *   a plain read taken earlier would re-read the pre-lock InnoDB
 *   REPEATABLE READ snapshot and never see a concurrent winner's committed
 *   cumulative state (the snapshot-poisoning failure F-06 closed for
 *   payouts). Non-MySQLi drivers (the SQLite test lane) take the plain
 *   in-transaction re-read: one connection serializes writers.
 *
 * `insert()` cold-creates the order-level anchor row; the UNIQUE
 * (order_id) physically backstops the cold-create race (the losing
 * writer's insert fails inside its boundary and is redelivered).
 *
 * `saveApplied()` persists the new cumulative state (order-level columns
 * + the per-creator applied rows rewritten) — ALWAYS inside the caller's
 * transaction, in the same boundary as the ledger append and the audit
 * row, so an allocation state advance can never survive a failed ledger
 * append.
 *
 * @covers FIN-002 P1-RF-01
 */
interface RefundAllocationRepositoryInterface
{
    /**
     * Locking identity read for one order's allocation anchor: null when
     * no anchor exists yet (the caller's cold-create branch).
     */
    public function lockForOrder(int $orderId): ?RefundAllocation;

    /**
     * Cold-create the order-level anchor row (zeros; snapshot T/D); the
     * id is assigned. Throws on the UNIQUE collision when a concurrent
     * writer already created the anchor.
     */
    public function insert(RefundAllocation $allocation): int;

    /**
     * Persist the applied cumulative state (order-level columns + the
     * per-creator applied rows) inside the caller's open transaction.
     */
    public function saveApplied(RefundAllocation $allocation): void;
}
