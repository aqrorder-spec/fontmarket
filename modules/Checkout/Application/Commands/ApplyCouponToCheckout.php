<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Commands;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Application\Queries\CheckoutSessionQuery;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;
use Modules\Promotion\Application\Contracts\CartPromotionInterface;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
use Common\Tx\AtomicTransaction;
use Throwable;

/**
 * Coupon-attach use case (PRD §6.10 MKT; the buyer-side apply lane).
 *
 * Steps:
 *   1. Permission floor: CHECKOUT_EXECUTE on the request-scoped actor
 *      (same gate as initiation — the coupon lane is part of checkout).
 *   2. Load the session buyer-scoped (IDOR floor) and assert it is still
 *      'initiated' (TransitionGuard: confirmed/terminal sessions are
 *      immutable — a coupon can never alter a placed order).
 *   3. Server-side evaluation through the frozen Promotion seam
 *      (CartPromotionInterface::evaluate) against the SNAPSHOT-derived
 *      subtotal and license template ids — the verdict is informational:
 *      confirm always re-evaluates LIVE (CHK-002 discipline).
 *   4. Persist the coupon code + re-derived display totals through the
 *      repository's dedicated updateCoupon() write path.
 *   5. Return the refreshed session view (the landing page re-renders
 *      with the discount row applied).
 *
 * @covers MKT-001 MKT-002 CHK-002
 */
final class ApplyCouponToCheckout
{
    public function __construct(
        private readonly CheckoutSessionRepositoryInterface $sessions,
        private readonly CartPromotionInterface $promotions,
        private readonly Authorizer $authorizer,
        private readonly CheckoutSessionQuery $sessionQuery,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks CHECKOUT_EXECUTE
     * @throws CheckoutSessionNotFound                          session unknown or foreign (IDOR)
     * @throws \Common\State\InvalidTransitionException          session not in 'initiated'
     * @throws InvalidCoupon                                     server-side refusal (machine reason)
     */
    public function handle(int $userId, string $sessionRef, string $couponCode): CheckoutSessionView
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
                'checkout.apply_coupon',
                'coupon state changes require the initiated status',
            );
        }

        $couponCode = strtoupper(trim($couponCode));

        // (3) Server-side evaluation over the snapshot facts.
        [$subtotal, $templateIds] = $this->snapshotFacts($session);

        $evaluation = $this->promotions->evaluate($couponCode, $userId, $subtotal, $templateIds);

        // (4) Dedicated write path: coupon code + display totals.
        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04f): the conditional write runs
        // under the AtomicTransaction boundary (TXN-001 — the bare
        // transBegin/transCommit pair is gone).
        $updated = $session->withCoupon($evaluation->code, $evaluation->discountMinor);

        $moved = AtomicTransaction::run(
            'checkout.apply_coupon#' . $sessionRef,
            function () use ($session, $evaluation, $updated): bool {
                return $this->sessions->updateCoupon(
                    (int) $session->id,
                    CheckoutSessionStatus::INITIATED,
                    $evaluation->code,
                    $updated->discountMinor,
                    $updated->taxMinor,
                    $updated->totalMinor,
                );
            },
        );

        if (! $moved) {
            // PM1-CHK-01 (2026-12-28): the conditional write refused — the
            // session raced past 'initiated' between the status pre-check
            // and this write (e.g. a concurrent confirm). Re-derive the
            // typed failure from the row's CURRENT committed state — the
            // same vocabulary the pre-check uses.
            $fresh = $this->sessions->findByRefAndBuyer($sessionRef, $userId);

            throw new \Common\State\InvalidTransitionException(
                $fresh?->statusValue() ?? CheckoutSessionStatus::INITIATED->value,
                CheckoutSessionStatus::INITIATED->value,
                'checkout.apply_coupon',
                'coupon state changes require the initiated status',
            );
        }

        // (5) Refreshed landing view.
        $view = $this->sessionQuery->findForBuyer($userId, $sessionRef);

        if ($view === null) {
            throw CheckoutSessionNotFound::forRef($sessionRef);
        }

        return $view;
    }

    /**
     * Snapshot-derived evaluation facts: the ACTIVE-line subtotal and the
     * distinct license template ids on those lines.
     *
     * @return array{0: int, 1: list<int>}
     */
    private function snapshotFacts(CheckoutSession $session): array
    {
        $snapshot = $session->decodedSnapshot();
        $rows     = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];

        $subtotal    = 0;
        $templateIds = [];

        foreach ($rows as $row) {
            $lineTotal = (int) ($row['line_total_minor'] ?? 0);

            if ($lineTotal <= 0) {
                continue;
            }

            $subtotal += $lineTotal;

            $templateId = (int) ($row['template_id'] ?? 0);

            if ($templateId > 0 && ! in_array($templateId, $templateIds, true)) {
                $templateIds[] = $templateId;
            }
        }

        return [$subtotal, $templateIds];
    }
}
