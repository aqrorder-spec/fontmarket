<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Domain\Entities\PayoutTransaction;

/**
 * Payout transaction repository (FIN-005/006): provider transfer rows.
 * ReconcilePayouts consumes the 'sent' listing to build reconciliation
 * items (fake provider, DEC-006/011).
 *
 * @covers FIN-005 FIN-006
 */
interface PayoutTransactionRepositoryInterface
{
    public function insert(PayoutTransaction $transaction): int;

    public function find(int $id): ?PayoutTransaction;

    /** Persist a status change (guarded by PayoutTransactionStatus::MAP). */
    public function updateStatus(PayoutTransaction $transaction): void;

    /**
     * 'sent' transactions at least RECONCILE_WINDOW_SECONDS old (0 = all),
     * oldest first — the reconciliation work list.
     *
     * @return list<PayoutTransaction>
     */
    public function listSentOlderThan(int $windowSeconds, int $limit): array;

    /** All transfers for one payout request (history). */
    public function listForRequest(int $payoutRequestId): array;

    /** Any-scope listing (admin reconciliation page; newest first). */
    public function listAll(PageRequest $page): PageResult;
}
