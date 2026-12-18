<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Finance\Application\Contracts\PayableQueryInterface;
use Modules\Finance\Application\DTO\PayoutView;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutRequest;
use Modules\Finance\Domain\Events\PayoutRequested;
use Modules\Finance\Domain\Exceptions\InsufficientPayable;
use Modules\Finance\Domain\Exceptions\PayoutExceedsPayable;

/**
 * Request a payout (FIN-004; invariants 10/13).
 *
 * Authorization: requirePermissionOrOwnership(FINANCE_PAYOUTS_REQUEST,
 * creatorId) — the creator group carries the permission (Permissions
 * GROUP_MATRIX), so a self-request passes via permission AND ownership;
 * ops-created requests pass via the permission alone.
 *
 * Payable check (invariant 10): payable = credits - debits on the
 * creator's ledger accounts (gross - fee - refunds - adjustments -
 * previous payouts); amount > payable → PayoutExceedsPayable;
 * amount < FinanceRules::PAYOUT_MIN_MINOR (only when > 0, TBD DEC-011) →
 * InsufficientPayable.
 *
 * Emits 'finance.payout_requested' through the transactional outbox
 * (invariant 15) and audits 'finance.payout_requested'.
 *
 * @covers FIN-004
 */
final class RequestPayout
{
    public function __construct(
        private readonly PayoutRequestRepositoryInterface $payoutRequests,
        private readonly PayableQueryInterface $payableQuery,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws PayoutExceedsPayable amount above the creator's payable balance
     * @throws InsufficientPayable  amount below the (TBD) payout minimum
     * @throws \Common\Authorization\AuthorizationDeniedException
     */
    public function handle(
        ActorContext $actor,
        int $creatorId,
        int $amountMinor,
        string $currency,
        string $reason = '',
    ): PayoutView {
        Authorizer::forActor($actor)->requirePermissionOrOwnership(
            Permissions::FINANCE_PAYOUTS_REQUEST,
            $creatorId,
        );

        if ($amountMinor <= 0) {
            throw InsufficientPayable::notPositive($amountMinor);
        }

        $payable = $this->payableQuery->payableForCreator($creatorId, $currency);

        if ($amountMinor > $payable) {
            throw PayoutExceedsPayable::forAmount($amountMinor, $payable, $currency);
        }

        $minimum = FinanceRules::PAYOUT_MIN_MINOR;

        if ($minimum > 0 && $amountMinor < $minimum) {
            throw InsufficientPayable::belowMinimum($amountMinor, $minimum, $currency);
        }

        $now     = $this->clock->now();
        $request = PayoutRequest::new(
            'PO-' . OpaqueId::generate()->__toString(),
            $creatorId,
            $amountMinor,
            $currency,
            (int) $actor->userId,
            $reason,
            $now,
        );

        $requestId = $this->payoutRequests->insert($request);

        $this->outbox->append(new PayoutRequested(
            $request->payoutRef,
            $creatorId,
            $amountMinor,
            $currency,
            $now,
        ));

        $this->audit->record(
            'finance.payout_requested',
            'payout_request',
            $requestId,
            [
                'payout_ref'   => $request->payoutRef,
                'creator_id'    => $creatorId,
                'amount_minor'  => $amountMinor,
                'currency'      => $currency,
                'requested_by'  => (int) $actor->userId,
            ],
        );

        return PayoutView::fromEntity($request, $requestId);
    }
}
