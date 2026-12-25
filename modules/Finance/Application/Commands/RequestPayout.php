<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Money\SupportedCurrencies;
use Common\Time\Clock;
use Modules\Finance\Application\Contracts\PayableQueryInterface;
use Modules\Finance\Application\DTO\PayoutView;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutRequest;
use Modules\Finance\Domain\Events\PayoutRequested;
use Modules\Finance\Domain\Exceptions\InsufficientPayable;
use Modules\Finance\Domain\Exceptions\PayoutExceedsPayable;
use Common\Tx\AtomicTransaction;
use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;

/**
 * Request a payout (FIN-004; invariants 10/13).
 *
 * Authorization: requirePermissionOrOwnership(FINANCE_PAYOUTS_REQUEST,
 * creatorId) — the creator group carries the permission (Permissions
 * GROUP_MATRIX), so a self-request passes via permission AND ownership;
 * ops-created requests pass via the permission alone.
 *
 * F-05 (financial P0 wave) — the SERIALIZED availability boundary:
 * available = ledger payable - active payout reservations (the SUM of
 * every requested|approved payout of the SAME (creator_id, currency)).
 * ONE AtomicTransaction locks the creator's ledger account row (the
 * canonical (creator_id, currency) anchor — account_key UNIQUE
 * 'creator:{id}:{currency}', ADR-0028), re-reads the ledger payable AND
 * the active reservations INSIDE the boundary, enforces the bound, and
 * writes the request row + 'finance.payout_requested' outbox event +
 * audit row in the SAME transaction — two concurrent requests for one
 * creator/currency can never over-reserve the payable balance.
 *
 * Reservation lifecycle: requested/approved stay reserved; rejected and
 * failed RELEASE their slice (terminal — a new request re-reserves);
 * processed CONVERTS into the completed payout ledger movement
 * (ProcessPayout books the payout legs and the status change atomically
 * — the same funds are never both available and being paid).
 *
 * amount > available → PayoutExceedsPayable;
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
        private readonly LedgerAccountRepositoryInterface $accounts,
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

        $minimum = FinanceRules::PAYOUT_MIN_MINOR;

        if ($minimum > 0 && $amountMinor < $minimum) {
            throw InsufficientPayable::belowMinimum($amountMinor, $minimum, $currency);
        }

        // F04 (FIN-CP02): the canonical marketplace currency whitelist is
        // re-asserted BEFORE any side effect — the account anchor lock/create,
        // the request row, the outbox event and the audit row all sit below
        // this gate. Common\Money\SupportedCurrencies (IDR+USD, owner
        // decision 2026-12-22) is THE policy — reused, never a second
        // allowlist; the returned CANONICAL value is the only currency that
        // flows downstream, so a differently-cased input never mints a second
        // account bucket. Unsupported/empty throws (fail closed — zero
        // side effects).
        $currency = SupportedCurrencies::assertSupported($currency);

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

        // F-05: the serialized availability boundary — the creator's
        // ledger account row is the canonical (creator_id, currency)
        // anchor; the payable + the ACTIVE reservations re-read INSIDE,
        // the bound enforced, and the request + outbox + audit written
        // in the SAME three-valued-commit transaction.
        return AtomicTransaction::run(
            'payout_requests#' . $request->payoutRef,
            function () use ($request, $actor, $creatorId, $amountMinor, $currency, $now): PayoutView {
                // The anchor: the creator's account row — resolved by
                // IDENTITY with the LOCKING read as the boundary's FIRST
                // statement (F-06, run 51433194636 feedback: the old
                // find-then-lock shape ran findOrCreateCreatorAccount's
                // plain SELECT first, which established the InnoDB
                // REPEATABLE READ snapshot BEFORE the anchor lock was
                // acquired — the loser then blocked on the winner's lock,
                // but the payable/reservations SUMs below re-read that
                // pre-lock snapshot and never saw the winner's committed
                // reservation: BOTH concurrent requests were accepted and
                // over-reserved the payable). Null = the cold-create
                // branch (the unique (owner_type, creator_id, currency)
                // index's gap lock covers concurrent creators).
                $account = $this->accounts->lockCreatorAccountForUpdate($creatorId, $currency)
                    ?? $this->accounts->findOrCreateCreatorAccount($creatorId, $currency);

                if (! $account->isCreator() || (int) $account->creatorId !== $creatorId || $account->currency !== $currency) {
                    throw new \RuntimeException(sprintf(
                        'the creator account anchor for #%d (%s) resolved to a foreign row.',
                        $creatorId,
                        $currency,
                    ));
                }

                // Available = ledger payable - active reservations, both
                // re-read INSIDE the boundary (a concurrent request's
                // reservation is visible because its writer held this
                // same anchor lock while inserting).
                $payable   = max(0, $this->payableQuery->payableForCreator($creatorId, $currency));
                $reserved  = $this->payoutRequests->activeReservedMinorFor($creatorId, $currency);
                $available = $payable - $reserved;

                if ($amountMinor > $available) {
                    throw PayoutExceedsPayable::forAmount($amountMinor, max(0, $available), $currency);
                }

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
                        'payable_minor'  => $payable,
                        'reserved_minor' => $reserved,
                    ],
                );

                return PayoutView::fromEntity($request, $requestId);
            },
        );
    }
}
