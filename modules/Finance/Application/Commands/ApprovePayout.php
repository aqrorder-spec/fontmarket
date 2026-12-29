<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;
use Modules\Finance\Domain\Exceptions\PayoutRequestNotFound;

/**
 * Approve a payout request (FIN-004/005; invariant 13).
 *
 * requirePermission(FINANCE_PAYOUTS_APPROVE — finance/admin groups);
 * TransitionGuard requested→approved via PayoutRequestStatus::MAP;
 * the approver id is stamped on the request and audited
 * ('finance.payout_approved'). Rejection/failed paths are modelled by the
 * same machine but carry no dedicated endpoint (TBD workflow surface).
 *
 * @covers FIN-004
 */
final class ApprovePayout
{
    public function __construct(
        private readonly PayoutRequestRepositoryInterface $payoutRequests,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws PayoutRequestNotFound unknown id
     * @throws \Common\State\InvalidTransitionException illegal state change
     * @throws \Common\Authorization\AuthorizationDeniedException
     */
    public function handle(ActorContext $actor, int $payoutRequestId): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::FINANCE_PAYOUTS_APPROVE);

        $request = $this->payoutRequests->find($payoutRequestId);

        if ($request === null) {
            throw PayoutRequestNotFound::forId($payoutRequestId);
        }

        PayoutRequestStatus::assertTransition(
            $request->status,
            PayoutRequestStatus::Approved->value,
            sprintf('payout_request #%d', $payoutRequestId),
        );

        $now = $this->clock->now();

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the conditional transition
        // and its audit row share ONE AtomicTransaction boundary — a
        // failing audit write rolls the approval back (before the fix the
        // CAS committed FIRST and the audit row appended after: an audit
        // failure left an approved, unaudited payout).
        $moved = AtomicTransaction::run(
            'finance.approve_payout#' . $payoutRequestId,
            function () use ($request, $actor, $payoutRequestId, $now): bool {
                // FIN-001 (wave 3): conditional transition — a payout raced past
                // 'pending' by a parallel approver/worker moves NOTHING and
                // surfaces the typed failure (the guard above and the
                // compare-and-set agree).
                $moved = $this->payoutRequests->updateStatus(
                    $request
                        ->withStatus(PayoutRequestStatus::Approved->value, $now)
                        ->withApprovedBy((int) $actor->userId, $now),
                    $request->status,
                );

                if (! $moved) {
                    return false;
                }

                // The audit row lands in the SAME boundary as the CAS — a
                // failing audit write rolls the approval back with it.
                $this->audit->record(
                    'finance.payout_approved',
                    'payout_request',
                    $payoutRequestId,
                    [
                        'payout_ref'  => $request->payoutRef,
                        'creator_id'  => $request->creatorId,
                        'approved_by' => (int) $actor->userId,
                    ],
                );

                return true;
            },
        );

        if (! $moved) {
            throw new \Common\State\InvalidTransitionException(
                $request->status,
                PayoutRequestStatus::Approved->value,
                'payout_request#' . $payoutRequestId,
                'the payout raced past the expected state (conditional update moved 0 rows)',
            );
        }
    }
}
