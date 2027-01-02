<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Commands;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Tx\AtomicTransaction;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Application\Queries\CheckoutSessionQuery;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;
use Throwable;

/**
 * Coupon-detach use case (PRD §6.10 MKT; the buyer-side remove lane).
 *
 * The mirror of ApplyCouponToCheckout: same permission floor, same IDOR
 * floor, same 'initiated'-only state gate; then the repository's
 * clearCoupon() write path (code to NULL, discount back to the
 * no-promotion default, display total re-derived from the snapshot
 * subtotal).
 *
 * @covers MKT-001 CHK-002
 */
final class RemoveCouponFromCheckout
{
    public function __construct(
        private readonly CheckoutSessionRepositoryInterface $sessions,
        private readonly Authorizer $authorizer,
        private readonly CheckoutSessionQuery $sessionQuery,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks CHECKOUT_EXECUTE
     * @throws CheckoutSessionNotFound                          session unknown or foreign (IDOR)
     * @throws \Common\State\InvalidTransitionException          session not in 'initiated'
     */
    public function handle(int $userId, string $sessionRef): CheckoutSessionView
    {
        // (1) Permission floor.
        $this->authorizer->requirePermission(Permissions::CHECKOUT_EXECUTE);

        // (2) Buyer-scoped load + state floor.
        $session = $this->sessions->findByRefAndBuyer($sessionRef, $userId);

        if ($session === null) {
            throw CheckoutSessionNotFound::forRef($sessionRef);
        }

        // State floor (not a state-machine move): coupon state changes are
        // exclusive to 'initiated' sessions — a confirmed/terminal session
        // is immutable money history (CHK-003 discipline).
        if ($session->status() !== CheckoutSessionStatus::INITIATED) {
            throw new \Common\State\InvalidTransitionException(
                $session->statusValue(),
                CheckoutSessionStatus::INITIATED->value,
                'checkout.remove_coupon',
                'coupon state changes require the initiated status',
            );
        }

        if ($session->couponCode === null) {
            // Nothing attached: the state is already the target state —
            // idempotent no-op (never an error the buyer must react to).
            $view = $this->sessionQuery->findForBuyer($userId, $sessionRef);

            if ($view === null) {
                throw CheckoutSessionNotFound::forRef($sessionRef);
            }

            return $view;
        }

        $updated = $session->withoutCoupon();

        // PM-RIDER-02 (PM3-CAT-08): inside the AtomicTransaction kernel —
        // a silently failed statement can never commit through the bare
        // primitive.
        $moved = AtomicTransaction::run(
            'checkout_sessions#' . $session->id . ':coupon',
            function () use ($session, $updated) {
                return $this->sessions->clearCoupon(
                    (int) $session->id,
                    CheckoutSessionStatus::INITIATED,
                    $updated->discountMinor,
                    $updated->taxMinor,
                    $updated->totalMinor,
                );
            },
        );

        if (! $moved) {
            // PM1-CHK-01 (2026-12-28): the conditional write refused — the
            // session raced past 'initiated' between the status pre-check
            // and this write. Re-derive the typed failure from the row's
            // CURRENT committed state — the same vocabulary the pre-check
            // uses.
            $fresh = $this->sessions->findByRefAndBuyer($sessionRef, $userId);

            throw new \Common\State\InvalidTransitionException(
                $fresh?->statusValue() ?? CheckoutSessionStatus::INITIATED->value,
                CheckoutSessionStatus::INITIATED->value,
                'checkout.remove_coupon',
                'coupon state changes require the initiated status',
            );
        }

        $view = $this->sessionQuery->findForBuyer($userId, $sessionRef);

        if ($view === null) {
            throw CheckoutSessionNotFound::forRef($sessionRef);
        }

        return $view;
    }
}
