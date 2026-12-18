<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;

/**
 * Refund persistence (PAY-007; PRD §10.7 refunds).
 *
 * Refunds are SEPARATE movements: rows are never deleted and never
 * rewrite the original payment transaction; the status machine
 * (requested -> approved|processed|rejected) is guarded upstream by the
 * application command through TransitionGuard.
 *
 * @covers PAY-007
 */
interface RefundRepositoryInterface
{
    /** Persist a new refund row (status 'requested'); returns the id. */
    public function insert(Refund $refund): int;

    public function find(int $refundId): ?Refund;

    /** By public 'RF-...' reference. */
    public function findByReference(string $refundRef): ?Refund;

    /** @return list<Refund> refund history for one order */
    public function listForOrder(int $orderId): array;

    /**
     * The ONLY post-insert mutation: status (+ provider refund id and
     * processed_at when the transition carries them); guarded upstream
     * through TransitionGuard by the application command.
     */
    public function updateStatus(
        int $refundId,
        RefundStatus $to,
        ?string $providerRefundId,
        ?string $processedAt,
    ): void;
}
