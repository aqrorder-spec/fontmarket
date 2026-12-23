<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;

/**
 * Late-payment recovery case resolution (F-02, financial P0 wave): the
 * deterministic disposition write behind `spark payment:late-recovery
 * <id> --note "..." --by <adminUserId>`. One-way open -> resolved inside
 * ONE transaction (conditional single-writer — a repeated command never
 * double-resolves), with the 'payment.late_recovery_resolved' audit row
 * riding the same boundary.
 *
 * The refund/void/manual-review decision itself is the OPERATOR's (the
 * note is the audit record of what was done with the provider-held
 * funds); the captured money was never settled into the order/finance
 * pipeline, so no ledger movement belongs here.
 *
 * @covers F-02
 */
final class ResolveLateRecovery
{
    public function __construct(
        private readonly PaymentLateRecoveryRepositoryInterface $lateRecoveries,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return bool TRUE when THIS call resolved the case; FALSE when it
     *              was already resolved (or vanished) — idempotent
     */
    public function resolve(int $recoveryId, string $resolutionNote, int $resolvedBy): bool
    {
        return AtomicTransaction::run(
            'payment_late_recoveries#' . $recoveryId,
            function () use ($recoveryId, $resolutionNote, $resolvedBy): bool {
                $resolved = $this->lateRecoveries->resolve(
                    $recoveryId,
                    $resolutionNote,
                    $resolvedBy,
                    $this->clock->nowString(),
                );

                if ($resolved) {
                    $this->audit->record(
                        'payment.late_recovery_resolved',
                        'payment_late_recovery',
                        $recoveryId,
                        [
                            'resolved_by' => $resolvedBy,
                            'note'        => substr($resolutionNote, 0, 191),
                        ],
                    );
                }

                return $resolved;
            },
        );
    }
}
