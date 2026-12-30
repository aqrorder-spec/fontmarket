<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Authorization\ActorContextFactory;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;
use RuntimeException;

/**
 * Late-payment recovery case resolution (F-02, financial P0 wave): the
 * deterministic disposition write behind `spark payment:late-recovery
 * <id> --note "..." --by <adminUserId>`. One-way open -> resolved inside
 * ONE transaction (conditional single-writer — a repeated command never
 * double-resolves), with the 'payment.late_recovery_resolved' audit row
 * riding the same boundary.
 *
 * PM6-REM-01 (PM-AUD-06 PM6-PAY-01, 2026-12-30): the operator gate —
 * the F06-REM recipe on the last ungated decision surface. The
 * self-asserted `--by` id is resolved against the REAL RBAC directory
 * (ActorContextFactory::forUserId: a principal that exists) and must
 * hold finance.refunds.process (the 'finance' group / the admin
 * wildcard). An unknown or unprivileged operator is refused
 * fail-closed with an AUDITED refusal row and ZERO state movement —
 * the resolution of provider-held captured funds is an operator
 * decision, so the decision authority is verified, not assumed.
 *
 * The refund/void/manual-review decision itself is the OPERATOR's (the
 * note is the audit record of what was done with the provider-held
 * funds); the captured money was never settled into the order/finance
 * pipeline, so no ledger movement belongs here.
 *
 * @covers F-02 PM6-PAY-01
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
        // PM6-REM-01 (PM-AUD-06 PM6-PAY-01): the OPERATOR GATE — the
        // self-asserted CLI actor is resolved against the real RBAC
        // directory BEFORE any state work (the ResolveRefundManually F06
        // recipe verbatim). An unknown id (no principal) or a principal
        // without finance.refunds.process is refused fail-closed, with an
        // audited refusal.
        $operator = ActorContextFactory::forUserId($resolvedBy);

        if ($operator === null || ! Authorizer::forActor($operator)->can(Permissions::FINANCE_REFUNDS_PROCESS)) {
            log_message(
                'error',
                '[payment] late-recovery resolution REFUSED for case #{id}: operator #{operator} is not an authorized principal (finance.refunds.process required).',
                ['id' => $recoveryId, 'operator' => $resolvedBy],
            );

            $this->audit->record(
                'payment.late_recovery_refused_unauthorized',
                'user',
                $resolvedBy,
                [
                    'recovery_id'            => $recoveryId,
                    'operator_id'            => $resolvedBy,
                    'required_permission'   => Permissions::FINANCE_REFUNDS_PROCESS,
                    'correlation'           => 'payment.late_recovery',
                ],
            );

            throw new RuntimeException(sprintf(
                'Operator #%d is not an authorized principal for late-payment recovery resolution (finance.refunds.process required — the finance group or the admin wildcard).',
                $resolvedBy,
            ));
        }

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
